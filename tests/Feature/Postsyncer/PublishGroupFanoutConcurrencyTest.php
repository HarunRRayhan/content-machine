<?php

namespace Tests\Feature\Postsyncer;

use App\Actions\Postsyncer\PublishPostAction;
use App\Actions\Postsyncer\PublishVideoAction;
use App\Data\Postsyncer\PublishGroupData;
use App\Jobs\PublishPostGroupJob;
use App\Jobs\PublishVideoGroupJob;
use App\Models\Post;
use App\Models\PublishEvent;
use App\Models\Video;
use App\Models\Workspace;
use App\Support\LinkResolution\PublicUrlGuard;
use App\Support\Postsyncer\MediaUrlResolver;
use App\Support\Postsyncer\PostPublishPlanner;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\PublishState;
use App\Support\Postsyncer\VideoPublishPlanner;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Concerns\FakesPublishChannel;
use Tests\Concerns\PublishGroupConcurrencyFixture;
use Tests\TestCase;

/**
 * PUB-04 / D-19: prove the duplicate-delivery guard with the real PostgreSQL
 * table (unique composite index, SELECT ... FOR UPDATE row locking, and the
 * production run/lease token fence) instead of an interface fake.
 *
 * PHP workers are single-threaded, so "simultaneous" sibling settlements are
 * expressed as overlapping database guarantees: two sibling rows contend on
 * the same subject, the unique index rejects a duplicate create, the second
 * delivery fails its token check before any provider call, and the row lock
 * is verified against pg_locks while it is held.
 */
class PublishGroupFanoutConcurrencyTest extends TestCase
{
    use FakesPublishChannel;
    use PublishGroupConcurrencyFixture;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fakePublishChannel();
    }

    private function fakeHappyPostProvider(): void
    {
        Http::fake([
            'postsyncer.com/api/v1/posts' => Http::response(['id' => 42, 'status' => 'published'], 201),
            'postsyncer.com/api/v1/posts/42' => Http::response([
                'id' => 42,
                'workspace_id' => 15211,
                'content' => [['text' => 'Sibling race caption', 'media' => []]],
                'platforms' => [['platform' => 'facebook', 'account_id' => 100, 'settings' => [
                    'post_type' => 'POST', 'caption' => 'Sibling race caption',
                ]]],
                'status' => 'PUBLISHED',
            ], 200),
        ]);
    }

    /**
     * The tracer slice: two sibling settlements create exactly one public
     * group; the losing sibling is rejected by the run-token fence and both
     * private rows remain queryable by their own slot/sequence.
     */
    public function test_tracer_two_sibling_groups_create_exactly_one_public_group(): void
    {
        $this->fakeHappyPostProvider();
        $runToken = 'concurrency-run-tracer';
        [$post, $winner, $loser, $siblingLease] = $this->makeSiblingSubject($runToken);

        $this->assertInstanceOf(PublishGroupData::class, $winner);
        $this->assertSame($runToken, $winner->runToken);
        $this->assertSame(0, $winner->slot);

        // Two rows with distinct slots and sequences exist before the race.
        $before = $this->siblingGroupRows($post);
        $this->assertCount(2, $before);
        $this->assertSame([0, 1], $before->pluck('slot')->map(static fn ($v): int => (int) $v)->all());
        $this->assertSame([1, 1], $before->pluck('sequence')->map(static fn ($v): int => (int) $v)->all());
        $this->assertSame([$runToken, $runToken], $before->pluck('run_token')->all());

        $action = new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver));

        // Sibling A settles its own slot through the real child entry point.
        $action->handleGroup($post->fresh(), $winner, 'child-job-0', 1);
        $stagesAfterWinner = $this->publishEventStages();
        $providerCallsAfterWinner = Http::recorded()->count();

        // Sibling B is a stale replay: it must fail its run-token check before
        // any provider call, row mutation or event emission (T-3-04).
        $action->handleGroup($post->fresh(), $loser, 'child-job-1', 1);

        $this->assertSame($stagesAfterWinner, $this->publishEventStages());
        $this->assertSame($providerCallsAfterWinner, Http::recorded()->count());
        $this->assertNotContains('finalize', $this->publishEventStages());

        // Exactly one private row became a public group (a settled row with a
        // provider post id in its request payload). The loser's row is intact.
        $public = DB::table('publish_groups')
            ->where('workspace_id', (int) $post->workspace_id)
            ->where('subject_type', 'post')
            ->where('subject_id', (int) $post->getKey())
            ->where('state', 'succeeded')
            ->whereNotNull('request')
            ->get();
        $this->assertCount(1, $public);
        $this->assertSame(0, (int) $public->first()->slot);
        $this->assertSame('42', json_decode((string) $public->first()->request, true)['post_id']);

        $after = $this->siblingGroupRows($post);
        $this->assertCount(2, $after);
        $winnerRow = $after->firstWhere('slot', 0);
        $loserRow = $after->firstWhere('slot', 1);
        $this->assertNotNull($winnerRow);
        $this->assertNotNull($loserRow);
        $this->assertSame('succeeded', $winnerRow->state);
        $this->assertSame('running', $loserRow->state);
        $this->assertSame($siblingLease, $loserRow->lease_token);
        $this->assertNull($loserRow->request);

        // Queryable by the full composite key, not just the subject (D-07).
        foreach ($after as $row) {
            $this->assertSame(1, DB::table('publish_groups')
                ->where('workspace_id', (int) $post->workspace_id)
                ->where('subject_type', 'post')
                ->where('subject_id', (int) $post->getKey())
                ->where('slot', (int) $row->slot)
                ->where('sequence', (int) $row->sequence)
                ->count());
        }
    }

    /**
     * The unique composite index is the DB-level duplicate guard: a second
     * create of the same (workspace, subject, slot, sequence) is rejected by
     * PostgreSQL itself, while insertOrIgnore keeps the replay idempotent.
     */
    public function test_duplicate_composite_key_is_rejected_by_the_unique_index(): void
    {
        $runToken = 'concurrency-run-unique';
        [$post, $winner] = $this->makeSiblingSubject($runToken);
        $copy = $winner->toArray();

        $this->assertSame(1, DB::table('publish_groups')
            ->where('workspace_id', (int) $post->workspace_id)
            ->where('subject_type', 'post')
            ->where('subject_id', (int) $post->getKey())
            ->where('slot', $copy['slot'])
            ->where('sequence', $copy['sequence'])
            ->count());

        // insertOrIgnore is the production replay shape: a duplicate is a
        // no-op, not a second row.
        PublishState::saveGroupCheckpoint(
            $post,
            $copy['slot'],
            $copy['sequence'],
            'postsyncer',
            [
                'version' => 1,
                'operation_id' => 'concurrency-op-1',
                'state' => 'running',
                'current' => null,
            ],
            $runToken,
            $copy['leaseToken'],
        );

        $this->assertSame(1, DB::table('publish_groups')
            ->where('workspace_id', (int) $post->workspace_id)
            ->where('subject_type', 'post')
            ->where('subject_id', (int) $post->getKey())
            ->where('slot', $copy['slot'])
            ->where('sequence', $copy['sequence'])
            ->count());

        // A plain insert of the same key must raise the real unique violation.
        DB::beginTransaction();
        try {
            DB::table('publish_groups')->insert([
                'workspace_id' => (int) $post->workspace_id,
                'subject_type' => 'post',
                'subject_id' => (int) $post->getKey(),
                'provider' => 'postsyncer',
                'slot' => $copy['slot'],
                'sequence' => $copy['sequence'],
                'state' => 'running',
                'payload_hash' => str_repeat('a', 64),
                'run_token' => $runToken,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->fail('Expected PostgreSQL to reject the duplicate composite key.');
        } catch (QueryException $exception) {
            $this->assertStringContainsString('23505', $exception->getMessage());
        } finally {
            DB::rollBack();
        }

        $this->assertSame(2, $this->siblingGroupRows($post)->count());
    }

    /**
     * SELECT ... FOR UPDATE is a real PostgreSQL row lock, verified against
     * pg_locks while the transaction holds it (D-19).
     */
    public function test_sibling_row_is_locked_for_update_under_postgresql(): void
    {
        $runToken = 'concurrency-run-lock';
        [$post] = $this->makeSiblingSubject($runToken);

        $locked = null;
        $locks = [];
        DB::transaction(function () use ($post, &$locked, &$locks): void {
            $locked = DB::table('publish_groups')
                ->where('workspace_id', (int) $post->workspace_id)
                ->where('subject_type', 'post')
                ->where('subject_id', (int) $post->getKey())
                ->where('slot', 0)
                ->where('sequence', 1)
                ->lockForUpdate()
                ->first();

            $locks = $this->publishGroupsLocksForCurrentBackend();
        });

        $this->assertNotNull($locked);
        $this->assertNotEmpty($locks);
        // SELECT ... FOR UPDATE takes a RowShareLock on the relation. Row
        // locks themselves live in the tuple header until contended, so the
        // relation lock is the observable proof in pg_locks (D-19).
        $this->assertNotEmpty(array_filter(
            $locks,
            static fn (object $lock): bool => $lock->locktype === 'relation' && $lock->mode === 'RowShareLock',
        ));
        $this->assertSame('post', $locked->subject_type);
        $this->assertSame((int) $post->getKey(), (int) $locked->subject_id);
    }

    /**
     * A clean one-group subject: fanOut() freezes one planned group, creates
     * exactly one row and dispatches exactly one real child (no sibling row).
     *
     * @return array{Post, PublishGroupData}
     */
    private function makeSingleGroupSubject(string $runToken): array
    {
        $workspace = Workspace::factory()->create();
        $this->configureConcurrencyWorkspace($workspace);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'publish_state' => 'queued',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Sibling race caption'],
            'publish_progress' => [
                'version' => 1,
                'operation_id' => self::CONCURRENCY_OPERATION_ID,
                'run_token' => $runToken,
                'options' => ['confirm_ask' => false],
                'plan_hash' => null,
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => null,
                'state' => 'queued',
            ],
        ]);

        Bus::fake();
        $action = new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver));
        $action->fanOut(
            $post,
            ['confirm_ask' => false],
            $runToken,
            self::CONCURRENCY_OPERATION_ID,
            null,
            'parent-job-1',
            1,
        );

        $data = Bus::dispatched(PublishPostGroupJob::class)->first()->group;

        return [$post->fresh(), $data];
    }

    /**
     * Two genuine planned groups: LinkedIn always plans its own group and
     * Facebook goes into the remaining one, so the parent really aggregates
     * two settled rows rather than a planned row plus a stray sibling.
     *
     * @return array{Post, list<PublishGroupData>}
     */
    private function makeTwoGroupSubject(string $runToken): array
    {
        $workspace = Workspace::factory()->create();
        PostsyncerConfig::write($workspace, [
            'api_key' => 'test-api-key',
            'publish_enabled' => true,
            'languages' => [
                'bangla' => [
                    'workspace_id' => '15211',
                    'platforms' => [
                        'facebook' => ['account_id' => 100, 'handle' => '@harun'],
                        'linkedin' => ['account_id' => 200, 'handle' => 'harun'],
                    ],
                ],
            ],
            'post_types' => [
                'platforms' => [
                    'facebook' => ['text' => 'on', 'photo' => 'on'],
                    'linkedin' => ['text' => 'on', 'photo' => 'on'],
                ],
                'overrides' => [],
            ],
        ]);

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'publish_state' => 'queued',
            'language' => 'bn',
            'platforms' => ['facebook', 'linkedin'],
            'captions' => [
                'facebook' => 'Two group caption',
                'linkedin' => 'Two group caption',
            ],
            'publish_progress' => [
                'version' => 1,
                'operation_id' => self::CONCURRENCY_OPERATION_ID,
                'run_token' => $runToken,
                'options' => ['confirm_ask' => false],
                'plan_hash' => null,
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => null,
                'state' => 'queued',
            ],
        ]);

        Bus::fake();
        $action = new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver));
        $action->fanOut(
            $post,
            ['confirm_ask' => false],
            $runToken,
            self::CONCURRENCY_OPERATION_ID,
            null,
            'parent-job-1',
            1,
        );

        $groups = Bus::dispatched(PublishPostGroupJob::class)
            ->map(static fn (PublishPostGroupJob $job): PublishGroupData => $job->group)
            ->values()
            ->all();

        return [$post->fresh(), $groups];
    }

    /**
     * Settle each child row through the production token-checked writer. The
     * order of $groups is the settlement order, so tests can reverse it.
     *
     * @param  list<PublishGroupData>  $groups
     * @param  list<string>  $postIds
     */
    private function settleGroupRows(Post $post, array $groups, array $postIds): void
    {
        foreach ($groups as $index => $data) {
            $row = DB::table('publish_groups')
                ->where('workspace_id', (int) $post->workspace_id)
                ->where('subject_type', 'post')
                ->where('subject_id', (int) $post->getKey())
                ->where('slot', $data->slot)
                ->where('sequence', $data->sequence)
                ->first();
            $this->assertNotNull($row);

            PublishState::completeGroupCheckpoint(
                $post,
                $data->slot,
                $data->sequence,
                'postsyncer',
                (string) $row->run_token,
                (string) $row->lease_token,
                [
                    'index' => $data->slot,
                    'group_key' => $data->groupKey,
                    'post_id' => $postIds[$index],
                    'status' => 'PUBLISHED',
                    'platforms' => ['facebook'],
                    'language' => 'bn',
                ],
            );
        }
    }

    /**
     * A clean video subject with one planned group (video has no lease column).
     */
    private function makeVideoSubject(string $runToken): Video
    {
        $this->app->instance(
            PublicUrlGuard::class,
            new PublicUrlGuard(fn (): array => [['ip' => '142.250.0.1']]),
        );
        Http::fake([
            'drive.usercontent.google.com/*' => fn () => Http::response('fake-media-bytes', 200),
        ]);

        $workspace = Workspace::factory()->create();
        PostsyncerConfig::write($workspace, [
            'api_key' => 'test-api-key',
            'publish_enabled' => true,
            'video_publish_enabled' => true,
            'languages' => [
                'bangla' => [
                    'workspace_id' => '15211',
                    'platforms' => ['facebook' => ['account_id' => 100, 'handle' => '@harun']],
                ],
            ],
            'post_types' => ['platforms' => ['facebook' => ['reel' => 'on']], 'overrides' => []],
        ]);

        $video = Video::factory()->for($workspace)->create([
            'status' => 'recorded',
            'publish_state' => 'queued',
            'language' => 'bn',
            'video_drive_url' => 'https://drive.google.com/file/d/video/view',
            'cover_drive_url' => 'https://drive.google.com/file/d/cover/view',
            'captions' => ['main' => ['facebook' => ['caption' => 'FB reel caption']]],
            'postsyncer' => ['last_error' => 'older-run'],
            'publish_progress' => [
                'version' => 1,
                'operation_id' => self::CONCURRENCY_OPERATION_ID,
                'run_token' => $runToken,
                'options' => ['confirm_ask' => false, 'platforms' => ['facebook']],
                'plan_hash' => null,
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => null,
                'state' => 'queued',
            ],
        ]);

        Bus::fake();
        $action = new PublishVideoAction(new VideoPublishPlanner(new MediaUrlResolver));
        $action->fanOut(
            $video,
            ['platforms' => ['facebook'], 'confirm_ask' => false],
            $runToken,
            'parent-job-1',
            1,
        );

        return $video->fresh();
    }

    /**
     * Zero planned groups is a boundary: no child job and no public state flip.
     */
    public function test_zero_planned_groups_creates_no_child_and_no_state_flip(): void
    {
        $workspace = Workspace::factory()->create();
        $this->configureConcurrencyWorkspace($workspace);
        $runToken = 'concurrency-run-zero';

        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
            'publish_state' => 'queued',
            'language' => 'bn',
            'platforms' => ['facebook'],
            'captions' => ['facebook' => 'Zero group caption'],
            'publish_progress' => [
                'version' => 1,
                'operation_id' => self::CONCURRENCY_OPERATION_ID,
                'run_token' => $runToken,
                'options' => ['confirm_ask' => false],
                'plan_hash' => null,
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => null,
                'state' => 'running',
            ],
        ]);

        Bus::fake();
        $action = new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver));
        $action->aggregate(
            $post->fresh(),
            $post->publish_progress,
            ['confirm_ask' => false],
            $runToken,
        );

        Bus::assertNotDispatched(PublishPostGroupJob::class);
        Bus::assertNotDispatched(PublishVideoGroupJob::class);
        $this->assertSame('queued', $post->fresh()->publish_state);
        $this->assertSame(0, DB::table('publish_groups')
            ->where('subject_type', 'post')
            ->where('subject_id', $post->getKey())
            ->count());
        $this->assertNotContains('finalize', $this->publishEventStages());
        $this->assertNotContains('outcome', $this->publishEventStages());
    }

    /**
     * One planned group dispatches one child and the parent finalizes once it
     * settles. No extra sibling row is involved.
     */
    public function test_one_planned_group_creates_one_child_and_parent_finalizes(): void
    {
        $this->fakeHappyPostProvider();
        $runToken = 'concurrency-run-one';
        [$post, $data] = $this->makeSingleGroupSubject($runToken);

        $children = Bus::dispatched(PublishPostGroupJob::class);
        $this->assertCount(1, $children);
        $this->assertSame(0, $data->slot);

        $action = new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver));
        $action->handleGroup($post->fresh(), $data, 'child-job-0', 1);

        $fresh = $post->fresh();
        $action->aggregate(
            $fresh,
            $fresh->publish_progress,
            ['confirm_ask' => false],
            $runToken,
            (string) $fresh->publish_lease_id,
            self::CONCURRENCY_OPERATION_ID,
            'parent-job-0',
            1,
        );

        $after = $fresh->fresh();
        $this->assertSame('succeeded', $after->publish_state);
        $this->assertSame('42', $after->postsyncer['groups'][0]['post_id']);
        $this->assertSame(1, DB::table('publish_groups')
            ->where('subject_id', $post->getKey())
            ->where('state', 'succeeded')
            ->count());
        $this->assertSame(1, count(array_filter(
            $this->publishEventStages(),
            static fn (string $stage): bool => $stage === 'finalize',
        )));
    }

    /**
     * Two siblings settling in opposite orders derive the same final public
     * state and the same published groups from the locked rows (D-17).
     */
    public function test_final_state_is_order_independent(): void
    {
        $runA = 'concurrency-run-order-a';
        [$postA, $groupsA] = $this->makeTwoGroupSubject($runA);
        $this->assertCount(2, $groupsA);
        $this->settleGroupRows($postA, $groupsA, ['100', '200']);

        $action = new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver));
        $freshA = $postA->fresh();
        $action->aggregate(
            $freshA,
            $freshA->publish_progress,
            ['confirm_ask' => false],
            $runA,
            (string) $freshA->publish_lease_id,
            self::CONCURRENCY_OPERATION_ID,
            'parent-job-1',
            1,
        );

        $runB = 'concurrency-run-order-b';
        [$postB, $groupsB] = $this->makeTwoGroupSubject($runB);
        $this->settleGroupRows($postB, array_reverse($groupsB), ['200', '100']);

        $freshB = $postB->fresh();
        $action->aggregate(
            $freshB,
            $freshB->publish_progress,
            ['confirm_ask' => false],
            $runB,
            (string) $freshB->publish_lease_id,
            self::CONCURRENCY_OPERATION_ID,
            'parent-job-1',
            1,
        );

        $this->assertSame('succeeded', $freshA->fresh()->publish_state);
        $this->assertSame('succeeded', $freshB->fresh()->publish_state);
        $this->assertEqualsCanonicalizing(
            $freshA->fresh()->postsyncer['groups'],
            $freshB->fresh()->postsyncer['groups'],
        );
        $this->assertSame(2, DB::table('publish_groups')
            ->where('subject_id', $postB->getKey())
            ->where('state', 'succeeded')
            ->count());
    }

    /**
     * D-18: a failed sibling keeps the whole item out of `succeeded`, writes no
     * `partial` state, leaves successful rows queryable and emits one correlated
     * outcome event (after the transaction) instead of a finalize.
     */
    public function test_failed_sibling_prevents_success_flip(): void
    {
        $this->fakeHappyPostProvider();
        $runToken = 'concurrency-run-failed';
        [$post, $winner] = $this->makeSiblingSubject($runToken);

        $action = new PublishPostAction(new PostPublishPlanner(new MediaUrlResolver));
        $action->handleGroup($post->fresh(), $winner, 'child-job-0', 1);

        DB::table('publish_groups')
            ->where('workspace_id', (int) $post->workspace_id)
            ->where('subject_type', 'post')
            ->where('subject_id', (int) $post->getKey())
            ->where('slot', 1)
            ->update([
                'state' => 'failed',
                'error' => 'Provider rejected the group.',
                'updated_at' => now(),
            ]);

        $fresh = $post->fresh();
        $stateBefore = $fresh->publish_state;
        $action->aggregate(
            $fresh,
            $fresh->publish_progress,
            ['confirm_ask' => false],
            $runToken,
            (string) $fresh->publish_lease_id,
            self::CONCURRENCY_OPERATION_ID,
            'parent-job-0',
            1,
        );

        $after = $fresh->fresh();
        $this->assertSame($stateBefore, $after->publish_state);
        $this->assertNotSame('partial', $after->publish_state);
        $this->assertNotSame('succeeded', $after->publish_progress['state']);

        // Successful sibling stays private and queryable; the failed row too.
        $this->assertSame(1, DB::table('publish_groups')
            ->where('subject_id', $post->getKey())
            ->where('state', 'succeeded')
            ->count());
        $this->assertSame('failed', DB::table('publish_groups')
            ->where('subject_id', $post->getKey())
            ->where('slot', 1)
            ->first()->state);

        $stages = $this->publishEventStages();
        $this->assertNotContains('finalize', $stages);
        $outcomes = array_values(array_filter(
            $this->publishEventContexts(),
            static fn (array $context): bool => ($context['stage'] ?? null) === 'outcome',
        ));
        $this->assertCount(1, $outcomes);
        $this->assertSame(self::CONCURRENCY_OPERATION_ID, $outcomes[0]['operation_id']);
        $this->assertSame($runToken, $outcomes[0]['run_token']);
        $this->assertSame('parent-job-0', $outcomes[0]['job_id']);
        $this->assertSame('not_succeeded', $outcomes[0]['payload']['outcome']);
        $this->assertStringContainsString('group_not_succeeded', $outcomes[0]['payload']['reason']);
        $this->assertSame(1, PublishEvent::query()
            ->where('publishable_type', Post::class)
            ->where('publishable_id', $post->getKey())
            ->where('stage', 'outcome')
            ->count());
    }

    /**
     * Video twin: the same all-or-nothing rule holds without a subject lease.
     */
    public function test_video_failed_sibling_prevents_success_flip(): void
    {
        $runToken = 'concurrency-video-failed';
        $video = $this->makeVideoSubject($runToken);

        DB::table('publish_groups')
            ->where('workspace_id', (int) $video->workspace_id)
            ->where('subject_type', 'video')
            ->where('subject_id', (int) $video->getKey())
            ->update([
                'state' => 'failed',
                'error' => 'Provider rejected the group.',
                'updated_at' => now(),
            ]);

        $fresh = $video->fresh();
        $stateBefore = $fresh->publish_state;
        $action = new PublishVideoAction(new VideoPublishPlanner(new MediaUrlResolver));
        $action->aggregate(
            $fresh,
            $fresh->publish_progress,
            ['platforms' => ['facebook'], 'confirm_ask' => false],
            $runToken,
            self::CONCURRENCY_OPERATION_ID,
            'parent-job-1',
            1,
        );

        $after = $fresh->fresh();
        $this->assertSame($stateBefore, $after->publish_state);
        $this->assertNotSame('partial', $after->publish_state);
        $this->assertNotSame('succeeded', $after->publish_progress['state']);
        $this->assertSame('failed', DB::table('publish_groups')
            ->where('subject_id', $video->getKey())
            ->first()->state);

        $this->assertNotContains('finalize', $this->publishEventStages());
        $outcomes = array_values(array_filter(
            $this->publishEventContexts(),
            static fn (array $context): bool => ($context['stage'] ?? null) === 'outcome',
        ));
        $this->assertCount(1, $outcomes);
        $this->assertSame(self::CONCURRENCY_OPERATION_ID, $outcomes[0]['operation_id']);
        $this->assertSame($runToken, $outcomes[0]['run_token']);
        $this->assertSame('not_succeeded', $outcomes[0]['payload']['outcome']);
    }
}
