<?php

namespace Tests\Concerns;

use App\Actions\Postsyncer\PublishPostAction;
use App\Data\Postsyncer\PublishGroupData;
use App\Jobs\PublishPostGroupJob;
use App\Models\Post;
use App\Models\Workspace;
use App\Support\Postsyncer\MediaUrlResolver;
use App\Support\Postsyncer\PostPublishPlanner;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\PublishState;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * Shared setup for the real-PostgreSQL sibling-job concurrency proof (D-19).
 *
 * The fixture builds a workspace with usable PostSyncer settings, a queued
 * post in the exact progress shape EnqueuePostPublishAction writes, and two
 * sibling publish_groups rows with distinct slots that share one run token.
 * Every row is created through PublishState against the real unique index,
 * so the guard exercised by the concurrency test is the production one,
 * never an interface fake.
 */
trait PublishGroupConcurrencyFixture
{
    private const CONCURRENCY_OPERATION_ID = 'concurrency-op-1';

    /**
     * Workspace settings used by the sibling jobs' planner and client.
     */
    private function configureConcurrencyWorkspace(Workspace $workspace): void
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
     * Build one subject plus two sibling group rows, then return the frozen
     * child payloads. The first payload is the valid delivery (slot 0); the
     * second is a replay carrying a stale run token for slot 1, which is the
     * losing sibling the real guard must reject.
     *
     * @return array{Post, PublishGroupData, PublishGroupData, string}
     */
    private function makeSiblingSubject(string $runToken): array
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

        // fanOut() is the production parent path: it freezes the plan, creates
        // the slot-0 row with its own lease, and dispatches one real child.
        Queue::fake();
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

        /** @var PublishGroupData $winner */
        $winner = collect(Queue::pushed(PublishPostGroupJob::class))->first()->group;

        // The second sibling has its own slot, sequence and lease token, but
        // shares the parent's run token. It is a genuine second row in the
        // real table, not a fake collaborator.
        $siblingLease = 'sibling-slot-1-lease';
        $siblingKey = $winner->groupKey.'-sibling';
        PublishState::saveGroupCheckpoint(
            $post,
            1,
            1,
            'postsyncer',
            [
                'version' => 1,
                'operation_id' => self::CONCURRENCY_OPERATION_ID,
                'state' => 'running',
                'current' => [
                    'index' => 1,
                    'group_key' => $siblingKey,
                    'phase' => 'creating',
                    'idempotency_key' => 'sibling-slot-1-key',
                    'media_ids' => [],
                    'media_urls' => [],
                ],
            ],
            $runToken,
            $siblingLease,
        );

        // A stale delivery of the sibling row must be refused before it can
        // touch the provider or any group row (T-3-04/T-3-09).
        $loser = PublishGroupData::fromArray(array_merge($winner->toArray(), [
            'slot' => 1,
            'groupKey' => $siblingKey,
            'runToken' => 'stale-run-token',
            'leaseToken' => $siblingLease,
        ]));

        return [$post, $winner, $loser, $siblingLease];
    }

    /**
     * Locks actually held by the current PostgreSQL backend on publish_groups.
     * Used to prove SELECT ... FOR UPDATE takes a real row-level lock.
     *
     * @return list<object>
     */
    private function publishGroupsLocksForCurrentBackend(): array
    {
        return DB::select(
            "SELECT locktype, mode FROM pg_locks
             WHERE pid = pg_backend_pid() AND relation = 'publish_groups'::regclass",
        );
    }

    /**
     * All workspace-scoped group rows for a subject, in slot order.
     */
    private function siblingGroupRows(Post $post): object
    {
        return DB::table('publish_groups')
            ->where('workspace_id', (int) $post->workspace_id)
            ->where('subject_type', 'post')
            ->where('subject_id', (int) $post->getKey())
            ->orderBy('slot')
            ->get();
    }
}
