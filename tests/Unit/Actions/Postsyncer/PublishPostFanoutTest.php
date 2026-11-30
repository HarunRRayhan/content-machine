<?php

namespace Tests\Unit\Actions\Postsyncer;

use App\Actions\Postsyncer\PublishPostAction;
use App\Data\Postsyncer\PublishGroupData;
use App\Jobs\PublishPostGroupJob;
use App\Jobs\PublishPostJob;
use App\Models\Post;
use App\Models\PublishEvent;
use App\Models\Workspace;
use App\Support\Postsyncer\MediaUrlResolver;
use App\Support\Postsyncer\PostPublishPlanner;
use App\Support\Postsyncer\PostsyncerConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use ReflectionMethod;
use Tests\Concerns\FakesPublishChannel;
use Tests\TestCase;

/**
 * PUB-04 tracer: one parent, one child, one row, one final write (D-16/D-17).
 */
class PublishPostFanoutTest extends TestCase
{
    use FakesPublishChannel;
    use RefreshDatabase;

    private PublishPostAction $action;

    protected function setUp(): void
    {
        parent::setUp();

        // Direct construction is a locked compatibility contract (D-20).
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
            'captions' => ['facebook' => 'Fanout caption'],
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'fanout-op-1',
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
                'content' => [['text' => 'Fanout caption', 'media' => []]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Fanout caption',
                ]]],
                'status' => 'PUBLISHED',
            ], 200),
        ]);
    }

    public function test_tracer_one_group_fans_out_and_parent_finalizes_once(): void
    {
        $this->fakeHappyPostProvider();
        $workspace = Workspace::factory()->create();
        $this->configurePostWorkspace($workspace);
        $runToken = 'fanout-run-1';
        $post = $this->makePost($workspace, $runToken);

        Queue::fake();

        $this->action->fanOut(
            $post,
            ['confirm_ask' => false],
            $runToken,
            'fanout-op-1',
            null,
            'parent-job-1',
            1,
        );

        Queue::assertPushed(PublishPostGroupJob::class, 1);
        $pushed = collect(Queue::pushed(PublishPostGroupJob::class))->first();
        $data = $pushed->group;

        $this->assertInstanceOf(PublishGroupData::class, $data);
        $this->assertSame('post', $data->subjectType);
        $this->assertSame((int) $post->getKey(), $data->subjectId);
        $this->assertSame(0, $data->slot);
        $this->assertSame(1, $data->sequence);
        $this->assertSame('postsyncer', $data->provider);
        $this->assertSame($runToken, $data->runToken);
        $this->assertIsString($data->leaseToken);
        $this->assertSame('fanout-op-1', $data->operationId);
        $this->assertSame($data->toArray(), PublishGroupData::fromArray($data->toArray())->toArray());

        // The parent created exactly one row for the one planned group, with
        // the child's own lease and run token on it.
        $this->assertSame(1, DB::table('publish_groups')
            ->where('subject_type', 'post')
            ->where('subject_id', $post->getKey())
            ->count());
        $row = DB::table('publish_groups')->first();
        $this->assertSame(0, (int) $row->slot);
        $this->assertSame(1, (int) $row->sequence);
        $this->assertSame('postsyncer', $row->provider);
        $this->assertSame($runToken, $row->run_token);
        $this->assertSame($data->leaseToken, $row->lease_token);
        $this->assertSame('running', $row->state);

        // Child and parent are invoked synchronously here; the child never
        // finalizes and the parent writes the single final transition.
        $this->action->handleGroup($pushed->post->fresh(), $data, 'child-job-1', 1);

        $this->assertSame('succeeded', DB::table('publish_groups')->first()->state);

        $fresh = $post->fresh();
        $this->action->aggregate(
            $fresh,
            $fresh->publish_progress,
            ['confirm_ask' => false],
            $runToken,
            (string) $fresh->publish_lease_id,
            'fanout-op-1',
            'parent-job-1',
            1,
        );

        $fresh->refresh();
        $this->assertSame('succeeded', $fresh->publish_state);
        $this->assertSame('42', $fresh->postsyncer['groups'][0]['post_id']);
        $this->assertSame(1, PublishEvent::query()
            ->where('publishable_type', Post::class)
            ->where('publishable_id', $fresh->getKey())
            ->where('stage', 'finalize')
            ->count());
        $this->assertSame('succeeded', PublishEvent::query()
            ->where('stage', 'finalize')
            ->first()->payload['outcome']);
        $this->assertSame([
            'claim', 'checkpoint', 'checkpoint', 'checkpoint', 'finalize',
        ], $this->publishEventStages());
    }

    public function test_existing_handle_signature_and_direct_constructor_are_unchanged(): void
    {
        $handle = new ReflectionMethod(PublishPostAction::class, 'handle');
        $this->assertSame(
            ['post', 'options', 'runToken', 'operationId', 'leaseId', 'jobId', 'attempt'],
            array_map(static fn ($parameter): string => $parameter->getName(), $handle->getParameters()),
        );

        $constructor = new ReflectionMethod(PublishPostAction::class, '__construct');
        $this->assertSame(
            ['planner', 'recorder', 'postsyncerClient'],
            array_map(static fn ($parameter): string => $parameter->getName(), $constructor->getParameters()),
        );
    }

    public function test_child_job_never_finalizes_the_subject(): void
    {
        $source = (string) file_get_contents(base_path('app/Jobs/PublishPostGroupJob.php'));

        $this->assertStringNotContainsString('finalizeSuccess', $source);
        $this->assertStringContainsString('handleGroup', $source);
        $this->assertStringContainsString("':group:'", $source);
        $this->assertStringContainsString("':run:'", $source);
    }

    public function test_legacy_job_payload_keeps_the_synchronous_path(): void
    {
        $post = Post::factory()->create();
        $job = new PublishPostJob($post, ['confirm_ask' => false]);

        $this->assertFalse($job->fanOut);

        $legacy = unserialize(serialize(new PublishPostJob($post, [], 'legacy-run')));
        $this->assertInstanceOf(PublishPostJob::class, $legacy);
        $this->assertFalse($legacy->fanOut);
        $this->assertSame('post:'.$post->getKey().':run:legacy-run', $legacy->uniqueId());
    }
}
