<?php

namespace Tests\Feature\Postsyncer;

use App\Actions\Postsyncer\PublishPostAction;
use App\Data\Postsyncer\PublishGroupData;
use App\Jobs\PublishPostAggregateJob;
use App\Jobs\PublishPostGroupJob;
use App\Models\Post;
use App\Models\PublishEvent;
use App\Models\Workspace;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\MediaUrlResolver;
use App\Support\Postsyncer\PostPublishPlanner;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\PublishState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Concerns\FakesPublishChannel;
use Tests\TestCase;

/**
 * CR-01/WR-01/WR-02: the parent continuation that finalizes a fanned-out run,
 * the fail-closed row validator wired into the real path, and the child
 * failure record. The parent stays the sole writer of the final state (D-17)
 * and never falls back to a `partial` outcome (D-18).
 */
class PublishAggregateContinuationTest extends TestCase
{
    use FakesPublishChannel;
    use RefreshDatabase;

    private PublishPostAction $action;

    protected function setUp(): void
    {
        parent::setUp();

        $this->action = new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver));
        $this->fakePublishChannel();
    }

    private function configurePostWorkspace(Workspace $workspace): void
    {
        PostsyncerConfig::write($workspace, [
            'api_key' => 'test-api-key',
            'publish_enabled' => true,
            'languages' => [
                'bangla' => [
                    'workspace_id' => '15211',
                    'platforms' => [
                        'facebook' => ['account_id' => 100, 'handle' => '@harun'],
                    ],
                ],
            ],
            'post_types' => [
                'platforms' => ['facebook' => ['text' => 'on', 'photo' => 'on']],
                'overrides' => [],
            ],
        ]);
    }

    /**
     * Mirror the shape EnqueuePostPublishAction writes before dispatching.
     */
    private function makePost(Workspace $workspace, string $runToken): Post
    {
        return Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'publish_state' => 'queued',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Aggregate continuation caption'],
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'aggregate-op-1',
                'run_token' => $runToken,
                'options' => ['confirm_ask' => false],
                'plan_hash' => null,
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => null,
                'state' => 'queued',
            ],
        ]);
    }

    private function fakeHappyPostProvider(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['id' => 42, 'status' => 'published'], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [['text' => 'Aggregate continuation caption', 'media' => []]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Aggregate continuation caption',
                ]]],
                'status' => 'PUBLISHED',
            ], 200),
        ]);
    }

    /**
     * Fan out one post and return its single frozen child payload.
     */
    private function fanOutOneGroup(string $runToken = 'aggregate-run-1'): array
    {
        $this->fakeHappyPostProvider();
        $workspace = Workspace::factory()->create();
        $this->configurePostWorkspace($workspace);
        $post = $this->makePost($workspace, $runToken);

        Queue::fake();

        $this->action->fanOut(
            $post,
            ['confirm_ask' => false],
            $runToken,
            'aggregate-op-1',
            null,
            'parent-job-1',
            1,
        );

        /** @var PublishGroupData $data */
        $data = collect(Queue::pushed(PublishPostGroupJob::class))->first()->group;

        return [$post->fresh(), $data];
    }

    public function test_fan_out_dispatches_the_continuation_and_a_settled_child_pokes_it_again(): void
    {
        [$post, $data] = $this->fanOutOneGroup();

        Queue::assertPushed(PublishPostAggregateJob::class, 1);
        $initial = collect(Queue::pushed(PublishPostAggregateJob::class))->first();
        $this->assertSame(
            'post:'.$post->getKey().':aggregate:'.$data->runToken,
            $initial->uniqueId(),
        );
        $this->assertNotNull($initial->delay);

        // fanOut() never finalizes the subject: only the continuation may.
        $this->assertSame('running', $post->publish_state);

        // While the continuation is still queued, its unique lock collapses a
        // second dispatch into the same effective aggregate.
        dispatch(new PublishPostAggregateJob($post, $data->runToken, $data->options));
        Queue::assertPushed(PublishPostAggregateJob::class, 1);

        // Once it has run (lock released), a settled child pokes a fresh one.
        Queue::releaseUniqueJobLocks();
        $this->action->handleGroup($post->fresh(), $data, 'child-job-1', 1);

        Queue::assertPushed(PublishPostAggregateJob::class, 2);
    }

    public function test_the_continuation_settles_exactly_once_when_delivered_twice(): void
    {
        [$post, $data] = $this->fanOutOneGroup('aggregate-run-once');

        $this->action->handleGroup($post->fresh(), $data, 'child-job-1', 1);

        $continuation = collect(Queue::pushed(PublishPostAggregateJob::class))->last();
        $continuation->handle($this->action);
        // A released copy plus a child re-dispatch can both arrive; the second
        // delivery must be a no-op, not a second finalize.
        $continuation->handle($this->action);

        $fresh = $post->fresh();
        $this->assertSame('succeeded', $fresh->publish_state);
        $this->assertSame('42', $fresh->postsyncer['groups'][0]['post_id']);
        $this->assertSame(1, PublishEvent::query()
            ->where('publishable_type', Post::class)
            ->where('publishable_id', $fresh->getKey())
            ->where('stage', 'finalize')
            ->count());
    }

    public function test_rows_are_settled_only_when_every_planned_row_is_terminal_and_intact(): void
    {
        [$post, $data] = $this->fanOutOneGroup('aggregate-run-settled');
        $planned = $post->publish_progress['planned_groups'];

        // A queued/running sibling is not settled.
        $this->assertFalse(PublishState::allGroupRowsSettled($post, $data->runToken, $planned));

        $this->action->handleGroup($post->fresh(), $data, 'child-job-1', 1);

        $post = $post->fresh();
        $this->assertTrue(PublishState::allGroupRowsSettled($post, $data->runToken, $planned));

        // A planned group with no row is never settled.
        $this->assertFalse(PublishState::allGroupRowsSettled(
            $post,
            $data->runToken,
            [...$planned, ['index' => 99, 'group_key' => 'missing-slot']],
        ));

        // A corrupt row is never settled, even in a terminal-looking state.
        DB::table('publish_groups')->update(['state' => 'bogus']);
        $this->assertFalse(PublishState::allGroupRowsSettled($post, $data->runToken, $planned));

        // A succeeded row whose payload no longer names the planned group is
        // corrupt too.
        DB::table('publish_groups')->update([
            'state' => 'succeeded',
            'request' => json_encode(['index' => 0, 'group_key' => 'a-different-group']),
        ]);
        $this->assertFalse(PublishState::allGroupRowsSettled($post, $data->runToken, $planned));

        // A terminal failure is settled (the aggregate decides the outcome).
        DB::table('publish_groups')->update([
            'state' => 'failed',
            'request' => null,
        ]);
        $this->assertTrue(PublishState::allGroupRowsSettled($post, $data->runToken, $planned));
    }

    public function test_a_corrupt_row_stops_the_child_and_records_one_event(): void
    {
        [$post, $data] = $this->fanOutOneGroup('aggregate-run-corrupt');

        DB::table('publish_groups')->update(['state' => 'bogus']);

        $this->action->handleGroup($post->fresh(), $data, 'child-job-1', 1);

        $row = DB::table('publish_groups')->first();
        $this->assertSame('bogus', $row->state);
        $this->assertNull($row->request);
        $this->assertSame('running', $post->fresh()->publish_state);
        // No provider call and no checkpoint/finalize event after the claim.
        $this->assertCount(0, Http::recorded());
        $this->assertSame(
            ['claim', 'invalid_progress'],
            $this->publishEventStages(),
        );
        $context = $this->publishEventContexts()[1];
        $this->assertSame($data->runToken, $context['run_token']);
        $this->assertSame((int) $post->getKey(), $context['publishable_id']);
    }

    public function test_a_corrupt_row_stops_a_resumed_run_in_prepare_progress(): void
    {
        [$post, $data] = $this->fanOutOneGroup('aggregate-run-resume');

        DB::table('publish_groups')->update(['state' => 'bogus']);
        $post = $post->fresh();
        $state = new PublishState(
            PostsyncerConfig::fromWorkspace($post->workspace),
            $post->workspace,
            new PublishEventRecorder,
        );

        $result = $state->prepareProgress(
            $post,
            $post->publish_progress,
            ['hash' => 'hash-1', 'groups' => [], 'options' => ['confirm_ask' => false]],
            $data->runToken,
            null,
            [],
        );

        $this->assertNull($result);
        $this->assertSame('running', $post->fresh()->publish_state);
        $this->assertSame('bogus', DB::table('publish_groups')->first()->state);
        $this->assertSame(
            ['claim', 'invalid_progress'],
            $this->publishEventStages(),
        );
    }

    public function test_a_failed_child_records_only_its_own_row_and_one_event(): void
    {
        [$post, $data] = $this->fanOutOneGroup('aggregate-run-child-failed');

        $child = collect(Queue::pushed(PublishPostGroupJob::class))->first();
        $stateBefore = $post->publish_state;

        $child->failed(new RuntimeException('provider exploded'));

        $row = DB::table('publish_groups')->first();
        $this->assertSame('failed', $row->state);
        $this->assertStringContainsString('group_failed:RuntimeException', (string) $row->error);
        // The child never writes the subject's final state (D-17).
        $this->assertSame($stateBefore, $post->fresh()->publish_state);
        $this->assertNotSame('succeeded', $post->fresh()->publish_state);

        $outcomes = PublishEvent::query()->where('stage', 'outcome')->get();
        $this->assertCount(1, $outcomes);
        $this->assertSame('group_failed', $outcomes->first()->payload['outcome']);
        $this->assertSame($data->runToken, $outcomes->first()->run_token);
        $this->assertSame($data->slot, $outcomes->first()->payload['slot']);
    }

    public function test_a_late_child_failure_never_overwrites_a_settled_row(): void
    {
        [$post, $data] = $this->fanOutOneGroup('aggregate-run-late-failure');

        $this->action->handleGroup($post->fresh(), $data, 'child-job-1', 1);
        $this->assertSame('succeeded', DB::table('publish_groups')->first()->state);

        collect(Queue::pushed(PublishPostGroupJob::class))->first()
            ->failed(new RuntimeException('late failure'));

        $this->assertSame('succeeded', DB::table('publish_groups')->first()->state);
        $this->assertSame(0, PublishEvent::query()->where('stage', 'outcome')->count());
    }
}
