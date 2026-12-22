<?php

namespace Tests\Unit\Actions\Postsyncer;

use App\Actions\Postsyncer\EnqueuePostPublishAction;
use App\Jobs\PublishPostJob;
use App\Models\Post;
use App\Models\Workspace;
use App\Support\Postsyncer\PostsyncerConfig;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;
use Throwable;

class EnqueuePostPublishActionTest extends TestCase
{
    use RefreshDatabase;

    private function configureWorkspace(Workspace $workspace): void
    {
        PostsyncerConfig::write($workspace, [
            'publish_enabled' => true,
            'api_key' => 'test-api-key',
            'default_language' => 'bangla',
            'languages' => [
                'bangla' => ['workspace_id' => '15211', 'platforms' => []],
            ],
        ]);
    }

    public function test_it_checkpoints_an_operation_and_dispatches_atomically(): void
    {
        Queue::fake();

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
        ]);

        $queued = (new EnqueuePostPublishAction)->handle($post, $workspace, [
            'when' => '2026-09-02T09:20:00+06:00',
            'platforms' => ['facebook'],
            'confirm_ask' => false,
        ]);

        $progress = $queued->publish_progress;
        $this->assertIsArray($progress);
        $this->assertNotEmpty($progress['operation_id']);
        $this->assertNotEmpty($progress['run_token']);
        $this->assertSame('queued', $progress['state']);

        Queue::assertPushed(PublishPostJob::class, function (PublishPostJob $job) use ($queued, $progress): bool {
            return $job->post->is($queued)
                && $job->runToken === $progress['run_token']
                && $job->options['when'] === '2026-09-02T09:20:00+06:00';
        });
    }

    public function test_a_blocked_post_is_refused_before_anything_is_queued(): void
    {
        Queue::fake();

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'blocked',
            'blocked_reason' => 'Scheduler cannot publish it.',
        ]);

        $this->expectException(ValidationException::class);

        try {
            (new EnqueuePostPublishAction)->handle($post, $workspace, [
                'when' => '2026-09-02T09:20:00+06:00',
                'platforms' => ['facebook'],
            ]);
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('publish', $e->errors());
            $this->assertStringContainsString('This post is blocked', $e->errors()['publish'][0]);
            throw $e;
        } finally {
            Queue::assertNothingPushed();
            $this->assertNull($post->refresh()->publish_progress);
        }
    }

    public function test_queue_insert_failure_rolls_back_and_releases_the_unique_lock(): void
    {
        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'status' => 'ready',
        ]);
        $queuedJob = null;

        Event::listen(JobQueueing::class, function (JobQueueing $event) use (&$queuedJob): void {
            if ($event->job instanceof PublishPostJob) {
                $queuedJob = $event->job;
                throw new RuntimeException('queue insert failed');
            }
        });

        $exception = null;
        try {
            (new EnqueuePostPublishAction)->handle($post, $workspace, [
                'platforms' => ['facebook'],
                'confirm_ask' => false,
            ]);
        } catch (Throwable $thrown) {
            $exception = $thrown;
        }

        $this->assertInstanceOf(RuntimeException::class, $exception);
        $this->assertInstanceOf(PublishPostJob::class, $queuedJob);
        $this->assertSame('ready', $post->fresh()->status);
        $this->assertSame('idle', $post->fresh()->publish_state);
        $this->assertNull($post->fresh()->publish_progress);
        $this->assertDatabaseCount('jobs', 0);

        $lock = new UniqueLock(app(CacheRepository::class));
        $this->assertTrue($lock->acquire($queuedJob));
        $lock->release($queuedJob);
    }

    public function test_retry_preserves_original_options_and_operation_id(): void
    {
        Queue::fake();

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'publish_state' => 'failed',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'operation-1',
                'run_token' => 'old-run',
                'options' => [
                    'when' => '2026-09-02T09:20:00+06:00',
                    'confirm_ask' => false,
                ],
                'plan_hash' => null,
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => null,
                'state' => 'failed',
            ],
        ]);

        (new EnqueuePostPublishAction)->handle($post, $workspace, []);

        $progress = $post->fresh()->publish_progress;
        $this->assertSame('operation-1', $progress['operation_id']);
        $this->assertNotSame('old-run', $progress['run_token']);
        $this->assertSame('queued', $progress['state']);
        Queue::assertPushed(PublishPostJob::class, function (PublishPostJob $job): bool {
            return $job->options['when'] === '2026-09-02T09:20:00+06:00';
        });
    }

    public function test_retry_rejects_an_uncertain_create(): void
    {
        Queue::fake();

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'publish_state' => 'failed',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'operation-1',
                'run_token' => 'run-1',
                'options' => [],
                'plan_hash' => 'plan-1',
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => [
                    'index' => 0,
                    'group_key' => 'group-1',
                    'phase' => 'creating',
                    'idempotency_key' => 'request-1',
                    'media_ids' => [],
                ],
                'state' => 'uncertain',
            ],
        ]);

        $this->expectException(ValidationException::class);

        (new EnqueuePostPublishAction)->handle($post, $workspace, []);
    }

    public function test_retry_rejects_ask_confirmation_changes_with_retryable_media(): void
    {
        Queue::fake();

        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);
        $post = Post::factory()->for($workspace)->create([
            'publish_state' => 'failed',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'operation-1',
                'run_token' => 'run-1',
                'options' => ['confirm_ask' => false],
                'plan_hash' => 'plan-1',
                'planned_groups' => [['index' => 0, 'group_key' => 'group-1']],
                'completed_groups' => [],
                'current' => [
                    'index' => 0,
                    'group_key' => 'group-1',
                    'phase' => 'retryable',
                    'idempotency_key' => 'request-1',
                    'media_ids' => [915],
                ],
                'state' => 'failed',
            ],
        ]);

        $this->expectException(ValidationException::class);

        (new EnqueuePostPublishAction)->handle($post, $workspace, ['confirm_ask' => true]);

        Queue::assertNothingPushed();
    }

    public function test_retry_moves_a_missed_schedule_when_nothing_was_sent(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-22 08:00:00+06:00');

        $post = $this->failedScheduledPost([]);

        (new EnqueuePostPublishAction)->handle($post, $post->workspace, ['when' => '2026-12-23T02:31:00+06:00']);

        $progress = $post->fresh()->publish_progress;
        $this->assertSame('2026-12-23T02:31:00+06:00', $progress['options']['when']);
        $this->assertSame('2026-12-23T02:31:00+06:00', $progress['split']['socialreins']['when']);
        $this->assertNull($progress['current']);
        $this->assertNull($progress['plan_hash']);
        $this->assertSame([], $progress['planned_groups']);
        $this->assertSame('2026-12-22T05:49:00+06:00', $progress['rescheduled'][0]['from']);
        $this->assertSame('request-1', $progress['rescheduled'][0]['dropped_current']['idempotency_key']);
        Queue::assertPushed(PublishPostJob::class, fn (PublishPostJob $job): bool => $job->options['when'] === '2026-12-23T02:31:00+06:00');
    }

    public function test_retry_keeps_the_schedule_once_a_group_was_completed(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-22 08:00:00+06:00');

        $post = $this->failedScheduledPost([['index' => 0, 'post_id' => '1']]);

        (new EnqueuePostPublishAction)->handle($post, $post->workspace, ['when' => '2026-12-23T02:31:00+06:00']);

        $this->assertSame('2026-12-22T05:49:00+06:00', $post->fresh()->publish_progress['options']['when']);
    }

    public function test_retry_reads_a_time_without_an_offset_as_workspace_time(): void
    {
        Queue::fake();
        // 08:00 in Dhaka, so 07:00 local is already past although it is ahead of UTC now.
        $this->travelTo('2026-12-22 08:00:00+06:00');

        $post = $this->failedScheduledPost([]);

        (new EnqueuePostPublishAction)->handle($post, $post->workspace, ['when' => '2026-12-22T07:00:00']);

        $this->assertSame('2026-12-22T05:49:00+06:00', $post->fresh()->publish_progress['options']['when']);
    }

    public function test_retry_keeps_a_schedule_that_has_not_passed(): void
    {
        Queue::fake();
        $this->travelTo('2026-12-22 05:00:00+06:00');

        $post = $this->failedScheduledPost([]);

        (new EnqueuePostPublishAction)->handle($post, $post->workspace, ['when' => '2026-12-23T02:31:00+06:00']);

        $this->assertSame('2026-12-22T05:49:00+06:00', $post->fresh()->publish_progress['options']['when']);
    }

    /**
     * @param  list<array<string, mixed>>  $completed
     */
    private function failedScheduledPost(array $completed): Post
    {
        $workspace = Workspace::factory()->create();
        $this->configureWorkspace($workspace);

        return Post::factory()->for($workspace)->create([
            'publish_state' => 'failed',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'operation-1',
                'run_token' => 'run-1',
                'options' => ['when' => '2026-12-22T05:49:00+06:00', 'confirm_ask' => false],
                'split' => [
                    'postsyncer' => ['tiktok'],
                    'socialreins' => ['when' => '2026-12-22T05:49:00+06:00', 'platforms' => ['facebook']],
                ],
                'plan_hash' => 'plan-1',
                'planned_groups' => [['index' => 0, 'group_key' => 'group-1']],
                'completed_groups' => $completed,
                'current' => [
                    'index' => 0,
                    'group_key' => 'group-1',
                    'phase' => 'retryable',
                    'idempotency_key' => 'request-1',
                    'media_ids' => [915],
                ],
                'state' => 'failed',
            ],
        ]);
    }
}
