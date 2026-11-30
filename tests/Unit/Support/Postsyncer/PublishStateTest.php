<?php

namespace Tests\Unit\Support\Postsyncer;

use App\Models\Post;
use App\Models\Video;
use App\Models\Workspace;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\PostsyncerException;
use App\Support\Postsyncer\PublishState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\Concerns\FakesPublishChannel;
use Tests\TestCase;

/**
 * Shared publish-state tests. Both the post and video shapes go through the
 * one path-aware collaborator (D-06); the post-only lease step must never fire
 * for a Video (Pitfall 1).
 */
class PublishStateTest extends TestCase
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

    public function test_duplicate_guard_requires_success_and_an_existing_public_group(): void
    {
        $succeededWithGroup = Post::factory()->for($this->workspace)->create([
            'publish_state' => 'succeeded',
            'postsyncer' => ['groups' => [['post_id' => 4242, 'platform' => 'facebook']]],
        ]);
        $this->assertTrue($this->state->alreadySucceeded($succeededWithGroup));

        $succeededWithoutGroup = Post::factory()->for($this->workspace)->create([
            'publish_state' => 'succeeded',
            'postsyncer' => ['groups' => [['post_id' => null]]],
        ]);
        $this->assertFalse($this->state->alreadySucceeded($succeededWithoutGroup));

        $runningWithGroup = Post::factory()->for($this->workspace)->create([
            'publish_state' => 'running',
            'postsyncer' => ['groups' => [['post_id' => 4242]]],
        ]);
        $this->assertFalse($this->state->alreadySucceeded($runningWithGroup));
    }

    public function test_run_token_match_uses_hash_equals_on_the_exact_string(): void
    {
        $this->assertTrue($this->state->runTokenMatches(['run_token' => 'tok-123'], 'tok-123'));
        $this->assertFalse($this->state->runTokenMatches(['run_token' => 'tok-123'], 'other-token'));
        $this->assertFalse($this->state->runTokenMatches(['run_token' => 'tok-123'], 'tok-123 '));
        $this->assertFalse($this->state->runTokenMatches(['run_token' => ''], ''));
        $this->assertFalse($this->state->runTokenMatches([], 'tok-123'));
        $this->assertFalse($this->state->runTokenMatches(null, 'tok-123'));
    }

    public function test_checkpoint_writes_progress_inside_the_locked_transaction(): void
    {
        $post = Post::factory()->for($this->workspace)->create([
            'publish_state' => 'running',
            'approval_state' => 'approved',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'op-1',
                'run_token' => 'tok-1',
                'options' => [],
                'plan_hash' => 'hash-1',
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => null,
                'state' => 'running',
            ],
        ]);

        $progress = $post->publish_progress;
        $progress['completed_groups'] = [[
            'index' => 0,
            'group_key' => 'group-1',
            'post_id' => 99,
            'status' => 'OK',
            'platforms' => ['facebook'],
        ]];

        $this->assertTrue($this->state->saveProgressForRun($post, $progress, 'tok-1'));

        $post->refresh();
        $this->assertEqualsCanonicalizing($progress, $post->publish_progress);
    }

    public function test_checkpoint_rejects_a_stale_run_token_or_lease(): void
    {
        $post = Post::factory()->for($this->workspace)->create([
            'publish_state' => 'running',
            'approval_state' => 'approved',
            'publish_lease_id' => '550e8400-e29b-41d4-a716-446655440000',
            'publish_claimed_at' => now(),
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'op-1',
                'run_token' => 'tok-1',
                'options' => [],
                'plan_hash' => 'hash-1',
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => null,
                'state' => 'running',
            ],
        ]);
        $progress = $post->publish_progress;

        $leaseId = '550e8400-e29b-41d4-a716-446655440000';
        $this->assertFalse($this->state->saveProgressForRun($post, $progress, 'wrong-token', $leaseId));
        $this->assertFalse($this->state->saveProgressForRun($post, $progress, 'tok-1', '550e8400-e29b-41d4-a716-446655440001'));
        $this->assertTrue($this->state->saveProgressForRun($post, $progress, 'tok-1', $leaseId));
    }

    public function test_staged_plan_hash_check_fails_closed_with_the_verbatim_message(): void
    {
        $post = Post::factory()->for($this->workspace)->create([
            'publish_state' => 'running',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'op-1',
                'run_token' => 'tok-1',
                'options' => [],
                'plan_hash' => 'hash-1',
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => null,
                'state' => 'running',
            ],
        ]);
        $plan = ['hash' => 'hash-1', 'groups' => [['index' => 0, 'group_key' => 'group-1']]];

        $this->assertTrue($this->state->assertPlanUnchanged(
            $post,
            $plan,
            'tok-1',
            null,
            fn (): array => [...$plan, 'options' => []],
        ));

        $this->expectException(PostsyncerException::class);
        $this->expectExceptionMessage(
            'The post changed while the PostSyncer publish was running. Retry requires a new publish plan.'
        );
        $this->state->assertPlanUnchanged(
            $post,
            $plan,
            'tok-1',
            null,
            fn (): array => ['hash' => 'hash-changed', 'groups' => $plan['groups'], 'options' => []],
        );
    }

    public function test_checkpoint_event_survives_a_forced_publish_rollback(): void
    {
        $this->fakePublishChannel();

        $post = Post::factory()->for($this->workspace)->create([
            'publish_state' => 'running',
            'approval_state' => 'approved',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'op-1',
                'run_token' => 'tok-1',
                'options' => [],
                'plan_hash' => 'hash-1',
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => null,
                'state' => 'running',
            ],
        ]);
        $progress = $post->publish_progress;

        try {
            DB::transaction(function () use ($post, $progress): void {
                $this->state->saveProgressForRun($post, $progress, 'tok-1');
                // D-07: emitted after the checkpoint transaction returned,
                // never inside it. The enclosing transaction still rolls back.
                $this->state->recordCheckpointEvent(
                    $post,
                    'group-1',
                    0,
                    $progress,
                    'job-1',
                    'op-1',
                    'tok-1',
                );

                throw new RuntimeException('force rollback');
            });
        } catch (RuntimeException) {
            // Expected: the publish state rolls back; the log line must not.
        }

        $this->assertContains('checkpoint', $this->publishEventStages());
        $context = $this->publishEventContexts()[0];
        $this->assertSame('group-1', $context['group_key']);
        $this->assertSame('job-1', $context['job_id']);
        $this->assertSame('op-1', $context['operation_id']);
        $this->assertSame('tok-1', $context['run_token']);
        $this->assertSame(0, $context['payload']['completed']);
    }

    public function test_video_checkpoint_writes_only_progress_and_ignores_lease_arguments(): void
    {
        $video = Video::factory()->for($this->workspace)->create([
            'publish_state' => 'running',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'op-video-1',
                'run_token' => 'tok-video-1',
                'options' => [],
                'plan_hash' => 'hash-video-1',
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => null,
                'state' => 'running',
            ],
        ]);
        $progress = $video->publish_progress;
        $progress['completed_groups'] = [[
            'index' => 0,
            'group_key' => 'video-group-1',
            'post_id' => 77,
            'status' => 'OK',
            'platforms' => ['youtube'],
        ]];

        // A lease id passed for a Video must be ignored — Video has no lease
        // columns and the shared collaborator must never try to write them.
        $this->assertTrue($this->state->saveProgressForRun(
            $video,
            $progress,
            'tok-video-1',
            '550e8400-e29b-41d4-a716-446655440000',
        ));

        $video->refresh();
        $this->assertEqualsCanonicalizing($progress, $video->publish_progress);
        $this->assertArrayNotHasKey('publish_lease_id', $video->getAttributes());
        $this->assertArrayNotHasKey('publish_claimed_at', $video->getAttributes());
    }

    public function test_video_run_token_mismatch_is_rejected_and_duplicate_guard_noops(): void
    {
        $progress = [
            'version' => 1,
            'operation_id' => 'op-video-1',
            'run_token' => 'tok-video-1',
            'options' => [],
            'plan_hash' => 'hash-video-1',
            'planned_groups' => [],
            'completed_groups' => [],
            'current' => null,
            'state' => 'running',
        ];
        $video = Video::factory()->for($this->workspace)->create([
            'publish_state' => 'running',
            'publish_progress' => $progress,
        ]);

        $this->assertFalse($this->state->saveProgressForRun($video, $progress, 'other-token'));

        $duplicate = Video::factory()->for($this->workspace)->create([
            'publish_state' => 'succeeded',
            'postsyncer' => ['groups' => [['post_id' => 5150]]],
        ]);
        $this->assertTrue($this->state->alreadySucceeded($duplicate));
        $this->assertFalse($this->state->alreadySucceeded($video));
    }

    public function test_staged_video_plan_hash_check_keeps_the_path_specific_message(): void
    {
        $video = Video::factory()->for($this->workspace)->create([
            'publish_state' => 'running',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'op-video-1',
                'run_token' => 'tok-video-1',
                'options' => [],
                'plan_hash' => 'hash-video-1',
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => null,
                'state' => 'running',
            ],
        ]);
        $plan = ['hash' => 'hash-video-1', 'groups' => []];

        $this->assertTrue($this->state->assertPlanUnchanged(
            $video,
            $plan,
            'tok-video-1',
            null,
            fn (): array => [...$plan, 'options' => []],
        ));

        $this->expectException(PostsyncerException::class);
        $this->expectExceptionMessage(
            'The video changed while the PostSyncer publish was running. Retry requires a new publish plan.'
        );
        $this->state->assertPlanUnchanged(
            $video,
            $plan,
            'tok-video-1',
            null,
            fn (): array => ['hash' => 'hash-video-changed', 'groups' => [], 'options' => []],
        );
    }

    public function test_video_checkpoint_event_is_emitted_after_the_transaction(): void
    {
        $this->fakePublishChannel();

        $video = Video::factory()->for($this->workspace)->create([
            'publish_state' => 'running',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'op-video-1',
                'run_token' => 'tok-video-1',
                'options' => [],
                'plan_hash' => 'hash-video-1',
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => null,
                'state' => 'running',
            ],
        ]);
        $progress = $video->publish_progress;

        $this->assertTrue($this->state->saveProgressForRun($video, $progress, 'tok-video-1'));
        $this->state->recordCheckpointEvent(
            $video,
            'video-group-1',
            1,
            $progress,
            'job-video-1',
            'op-video-1',
            'tok-video-1',
        );

        $this->assertSame(['checkpoint'], $this->publishEventStages());
        $context = $this->publishEventContexts()[0];
        $this->assertSame(Video::class, $context['publishable_type']);
        $this->assertSame((int) $video->getKey(), $context['publishable_id']);
        $this->assertSame('video-group-1', $context['group_key']);
        $this->assertSame('job-video-1', $context['job_id']);
        $this->assertSame('op-video-1', $context['operation_id']);
        $this->assertSame('tok-video-1', $context['run_token']);
    }
}
