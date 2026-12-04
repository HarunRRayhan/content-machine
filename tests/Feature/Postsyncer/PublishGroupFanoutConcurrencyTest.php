<?php

namespace Tests\Feature\Postsyncer;

use App\Actions\Postsyncer\PublishPostAction;
use App\Data\Postsyncer\PublishGroupData;
use App\Support\Postsyncer\MediaUrlResolver;
use App\Support\Postsyncer\PostPublishPlanner;
use App\Support\Postsyncer\PublishState;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
}
