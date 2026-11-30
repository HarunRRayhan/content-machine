<?php

namespace Tests\Unit\Support\Postsyncer;

use App\Actions\Socialreins\PublishToSocialreinsAction;
use App\Actions\Socialreins\ReconcileSocialreinsGroupsAction;
use App\Actions\Socialreins\ResolveSocialreinsGroupAction;
use App\Actions\Socialreins\SettleSocialreinsSubjectAction;
use App\Contracts\SocialreinsClientContract;
use App\Models\Post;
use App\Models\SocialreinsGroup;
use App\Models\Video;
use App\Models\Workspace;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\PostsyncerException;
use App\Support\Postsyncer\PublishState;
use App\Support\Socialreins\SocialreinsConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\Concerns\FakesPublishChannel;
use Tests\TestCase;

/**
 * Real-PostgreSQL proof that the normalized `publish_groups` checkpoint and
 * the legacy `publish_progress` JSON mirror are written by the one PublishState
 * owner, that bad rows fail closed, and that both providers and both subject
 * types share the same table (D-01..D-07).
 */
class PublishStateTableTest extends TestCase
{
    use FakesPublishChannel;
    use RefreshDatabase;

    private Workspace $workspace;

    private PublishState $state;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = Workspace::factory()->create();
        $this->state = new PublishState(
            PostsyncerConfig::fromArray([]),
            $this->workspace,
            new PublishEventRecorder,
        );
    }

    public function test_tracer_group_checkpoint_writes_table_and_json_mirror(): void
    {
        $post = Post::factory()->for($this->workspace)->create([
            'publish_state' => 'running',
            'approval_state' => 'approved',
            'publish_progress' => $this->progress('op-tracer', 'tok-tracer'),
        ]);

        $progress = $post->publish_progress;
        $progress['current'] = [
            'index' => 0,
            'group_key' => 'group-tracer',
            'idempotency_key' => 'idem-tracer',
            'phase' => 'creating',
            'media_ids' => [11],
            'media_urls' => ['https://cdn.example.test/a.png?expires=100&signature=abc'],
        ];

        $this->assertTrue($this->state->saveProgressForRun(
            $post, $progress, 'tok-tracer', null, 0, 1, 'postsyncer',
        ));

        $rows = $this->rowsFor('post', (int) $post->getKey());
        $this->assertCount(1, $rows);

        $row = $rows->first();
        $this->assertSame($this->workspace->id, (int) $row->workspace_id);
        $this->assertSame('postsyncer', $row->provider);
        $this->assertSame(0, (int) $row->slot);
        $this->assertSame(1, (int) $row->sequence);
        $this->assertSame('running', $row->state);
        $this->assertSame(PublishState::groupPayloadHash($progress), $row->payload_hash);

        $fresh = $post->fresh();
        $this->assertEqualsCanonicalizing($progress, $fresh->publish_progress);
        // The checkpoint write itself must never flip the publish outcome.
        $this->assertSame('running', $fresh->publish_state);
    }

    public function test_socialreins_group_creates_checkpoint_row(): void
    {
        Http::fake();

        $workspace = $this->socialreinsWorkspace();
        $post = $this->socialreinsPost($workspace);
        $before = $post->publish_progress;

        $derived = Mockery::mock(SocialreinsClientContract::class);
        $derived->shouldReceive('createGroup')
            ->once()
            ->andReturn([
                'group_id' => 'aaaaaaaa-0000-4000-8000-000000000001',
                'posts' => [[
                    'id' => 'bbbbbbbb-0000-4000-8000-000000000000',
                    'platform' => 'facebook',
                    'status' => 'scheduled',
                    'error' => null,
                    'targets' => [],
                ]],
                'expected_targets' => 1,
                'skipped' => [],
            ]);

        $injected = Mockery::mock(SocialreinsClientContract::class);
        $injected->shouldReceive('forLanguage')
            ->once()
            ->andReturn($derived);

        $resolve = Mockery::mock(ResolveSocialreinsGroupAction::class);
        $resolve->shouldReceive('markCreated')->once();

        $settle = Mockery::mock(SettleSocialreinsSubjectAction::class);
        $settle->shouldReceive('handle')->once();

        $action = new PublishToSocialreinsAction(
            settle: $settle,
            reconcile: Mockery::mock(ReconcileSocialreinsGroupsAction::class),
            resolve: $resolve,
            socialreinsClient: $injected,
        );

        $action->handle($post, [], 'job-sr-checkpoint');

        // The settled SocialReins store is still written by the existing path.
        $this->assertCount(1, SocialreinsGroup::query()->get());

        $rows = DB::table('publish_groups')
            ->where('workspace_id', $workspace->id)
            ->get();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame('socialreins', $row->provider);
        $this->assertSame('post', $row->subject_type);
        $this->assertSame((int) $post->getKey(), (int) $row->subject_id);
        $this->assertSame('job-sr-checkpoint', $row->run_token);

        // The JSON mirror stays valid for the legacy readers (D-02).
        $this->assertEqualsCanonicalizing($before, $post->fresh()->publish_progress);
    }

    public function test_video_group_creates_checkpoint_row(): void
    {
        $video = Video::factory()->for($this->workspace)->create([
            'publish_state' => 'running',
            'publish_progress' => $this->progress('op-video-table', 'tok-video-table'),
        ]);
        $progress = $video->publish_progress;

        $this->assertTrue($this->state->saveProgressForRun(
            $video, $progress, 'tok-video-table', 'ignored-lease', 0, 1, 'postsyncer', 'row-lease-token',
        ));

        $row = DB::table('publish_groups')
            ->where('workspace_id', $this->workspace->id)
            ->where('subject_type', 'video')
            ->where('subject_id', $video->getKey())
            ->sole();
        $this->assertSame('postsyncer', $row->provider);
        $this->assertSame('row-lease-token', $row->lease_token);
        $this->assertSame(PublishState::groupPayloadHash($progress), $row->payload_hash);

        $fresh = $video->fresh();
        // Video has no lease columns; the row token lives only in publish_groups.
        $this->assertArrayNotHasKey('publish_lease_id', $fresh->getAttributes());
        $this->assertArrayNotHasKey('publish_claimed_at', $fresh->getAttributes());
        $this->assertEqualsCanonicalizing($progress, $fresh->publish_progress);
    }

    public function test_fail_closed_missing_group_row_does_not_change_publish_state(): void
    {
        $post = $this->postWithPlannedGroup('op-fail-missing', 'tok-fail-missing');
        $progress = $post->publish_progress;

        try {
            $this->state->assertGroupRowsForRun(
                $post, $progress, 'job-missing', 'op-fail-missing', 'tok-fail-missing',
            );
            $this->fail('Expected a fail-closed exception for a missing group row.');
        } catch (PostsyncerException $exception) {
            $this->assertSame(PublishState::invalidProgressMessage($post), $exception->getMessage());
        }

        $fresh = $post->fresh();
        $this->assertSame('running', $fresh->publish_state);
        $this->assertEqualsCanonicalizing($progress, $fresh->publish_progress);
        $this->assertCount(0, $this->rowsFor('post', (int) $post->getKey()));
    }

    public function test_fail_closed_corrupt_group_row_emits_event_after_transaction(): void
    {
        $this->fakePublishChannel();

        $post = $this->postWithPlannedGroup('op-corrupt', 'tok-corrupt');
        $progress = $post->publish_progress;
        $this->insertGroupRow($post, $progress, 0, 1, 'postsyncer', ['state' => 'bogus']);

        try {
            $this->state->assertGroupRowsForRun(
                $post, $progress, 'job-corrupt', 'op-corrupt', 'tok-corrupt',
            );
            $this->fail('Expected a fail-closed exception for a corrupt group row.');
        } catch (PostsyncerException $exception) {
            $this->assertSame(PublishState::invalidProgressMessage($post), $exception->getMessage());
        }

        $this->assertSame(['invalid_progress'], $this->publishEventStages());
        $context = $this->publishEventContexts()[0];
        $this->assertSame('job-corrupt', $context['job_id']);
        $this->assertSame((int) $post->getKey(), $context['publishable_id']);
        $this->assertSame('op-corrupt', $context['operation_id']);
        $this->assertSame('tok-corrupt', $context['run_token']);
        $this->assertArrayNotHasKey('api_key', $context['payload']);
        $this->assertSame('running', $post->fresh()->publish_state);
    }

    public function test_duplicate_checkpoint_replay_is_idempotent(): void
    {
        $post = $this->postWithPlannedGroup('op-replay', 'tok-replay');
        $progress = $post->publish_progress;

        $this->assertTrue($this->state->saveProgressForRun(
            $post, $progress, 'tok-replay', null, 0, 1, 'postsyncer',
        ));
        $firstHash = $this->rowsFor('post', (int) $post->getKey())->first()->payload_hash;

        // A replay with a refreshed payload must not overwrite the first row.
        $changed = $progress;
        $changed['state'] = 'failed';
        $this->assertTrue($this->state->saveProgressForRun(
            $post, $changed, 'tok-replay', null, 0, 1, 'postsyncer',
        ));

        $rows = $this->rowsFor('post', (int) $post->getKey());
        $this->assertCount(1, $rows);
        $this->assertSame($firstHash, $rows->first()->payload_hash);
        $this->assertSame('running', $post->fresh()->publish_state);
    }

    public function test_group_rows_order_by_slot_then_sequence(): void
    {
        $post = $this->postWithPlannedGroup('op-order', 'tok-order');
        $progress = $post->publish_progress;

        $this->assertTrue(PublishState::saveGroupCheckpoint($post, 0, 1, 'postsyncer', $progress, 'tok-order'));
        $this->assertTrue(PublishState::saveGroupCheckpoint($post, 0, 2, 'postsyncer', $progress, 'tok-order'));
        $this->assertTrue(PublishState::saveGroupCheckpoint($post, 1, 1, 'postsyncer', $progress, 'tok-order'));

        $rows = $this->rowsFor('post', (int) $post->getKey());
        $this->assertCount(3, $rows);
        $this->assertSame([0, 0, 1], $rows->pluck('slot')->map(fn (mixed $v): int => (int) $v)->all());
        $this->assertSame([1, 2, 1], $rows->pluck('sequence')->map(fn (mixed $v): int => (int) $v)->all());
        $this->assertSame(PublishState::groupPayloadHash($progress), $rows->first()->payload_hash);
    }

    public function test_resumed_retry_validates_latest_sequence_for_each_group(): void
    {
        $post = $this->postWithPlannedGroup('op-resume', 'tok-resume');
        $progress = $post->publish_progress;

        // A retry after a failed attempt writes sequence 2, so a resumed run
        // must validate the latest row, not assume the first sequence exists.
        $this->insertGroupRow($post, $progress, 0, 2, 'postsyncer');

        $this->state->assertGroupRowsForRun(
            $post, $progress, 'job-resume', 'op-resume', 'tok-resume',
        );

        $this->assertSame(
            [2],
            $this->rowsFor('post', (int) $post->getKey())->pluck('sequence')->map(fn (mixed $v): int => (int) $v)->all(),
        );
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function rowsFor(string $subjectType, int $subjectId, ?string $provider = null): Collection
    {
        $query = DB::table('publish_groups')
            ->where('workspace_id', $this->workspace->id)
            ->where('subject_type', $subjectType)
            ->where('subject_id', $subjectId);

        if ($provider !== null) {
            $query->where('provider', $provider);
        }

        return $query->orderBy('slot')->orderBy('sequence')->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function progress(string $operationId, string $runToken): array
    {
        return [
            'version' => 1,
            'operation_id' => $operationId,
            'run_token' => $runToken,
            'options' => [],
            'plan_hash' => 'hash-1',
            'planned_groups' => [],
            'completed_groups' => [],
            'current' => null,
            'state' => 'running',
        ];
    }

    private function socialreinsWorkspace(): Workspace
    {
        $workspace = Workspace::factory()->create();
        PostsyncerConfig::write($workspace, ['post_types' => [
            'platforms' => [
                'facebook' => ['text' => 'on', 'photo' => 'on'],
            ],
        ]]);
        SocialreinsConfig::write($workspace, [
            'publish_driver' => 'socialreins',
            'base_url' => 'https://brain.test/v1',
            'webhook_secret' => 'whsec_test',
            'default_language' => 'english',
            'languages' => [
                'english' => ['set_id' => '11111111-1111-4111-8111-111111111111', 'token' => 'sr_set_live_english'],
            ],
        ]);

        return $workspace->fresh();
    }

    private function socialreinsPost(Workspace $workspace): Post
    {
        return Post::factory()->for($workspace)->create([
            'publish_state' => 'queued',
            'language' => 'en',
            'platforms' => ['facebook'],
            'captions' => ['English' => ['facebook' => ['caption' => 'Checkpoint caption']]],
        ]);
    }

    private function postWithPlannedGroup(string $operationId, string $runToken): Post
    {
        $progress = $this->progress($operationId, $runToken);
        $progress['planned_groups'] = [['index' => 0, 'group_key' => 'group-1']];

        return Post::factory()->for($this->workspace)->create([
            'publish_state' => 'running',
            'approval_state' => 'approved',
            'publish_progress' => $progress,
        ]);
    }

    /**
     * @param  array<string, mixed>  $progress
     * @param  array<string, mixed>  $overrides
     */
    private function insertGroupRow(
        Post $subject,
        array $progress,
        int $slot,
        int $sequence,
        string $provider,
        array $overrides = [],
    ): void {
        DB::table('publish_groups')->insert(array_merge([
            'workspace_id' => $this->workspace->id,
            'subject_type' => 'post',
            'subject_id' => $subject->getKey(),
            'provider' => $provider,
            'slot' => $slot,
            'sequence' => $sequence,
            'state' => 'running',
            'phase' => null,
            'payload_hash' => PublishState::groupPayloadHash($progress),
            'lease_token' => null,
            'run_token' => $progress['run_token'] ?? null,
            'poll_attempt' => 0,
            'error' => null,
            'request' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }
}
