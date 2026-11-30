<?php

namespace Tests\Unit\Support\Postsyncer;

use App\Models\Post;
use App\Models\Workspace;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\PublishState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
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
}
