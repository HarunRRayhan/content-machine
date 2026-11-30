<?php

namespace Tests\Unit\Jobs;

use App\Actions\Postsyncer\PublishPostAction;
use App\Jobs\PublishPostJob;
use App\Models\Post;
use App\Models\PublishEvent;
use App\Models\Workspace;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PostsyncerClient;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\PublishState;
use App\Support\Postsyncer\PublishWaitException;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Mockery;
use Tests\Concerns\FakesPublishChannel;
use Tests\TestCase;

/**
 * PUB-02 bounded-wait re-release seam (D-08/D-10/D-11/D-14). The authoritative
 * poll counter lives on the publish_groups row because release() re-pushes the
 * original serialized job payload; a mutated job property would be lost.
 */
class PublishWaitRereleaseTest extends TestCase
{
    use FakesPublishChannel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->fakePublishChannel();
    }

    protected function tearDown(): void
    {
        Cache::flush();
        Sleep::fake(false);

        parent::tearDown();
    }

    private function runningPost(): Post
    {
        return Post::factory()->create([
            'publish_state' => 'running',
            'publish_progress' => [
                'version' => 1,
                'operation_id' => 'operation-wait',
                'run_token' => 'run-1',
                'options' => ['when' => '2026-11-30T12:00:00+06:00'],
                'plan_hash' => 'plan-1',
                'planned_groups' => [['index' => 0, 'group_key' => 'group-0']],
                'completed_groups' => [],
                'current' => [
                    'index' => 0,
                    'group_key' => 'group-0',
                    'phase' => 'creating',
                    'idempotency_key' => 'op:0:group-0',
                    'media_ids' => [],
                ],
                'state' => 'running',
            ],
        ]);
    }

    private function checkpointRow(Post $post, int $pollAttempt = 0): void
    {
        PublishState::saveGroupCheckpoint(
            $post,
            0,
            1,
            'postsyncer',
            ['state' => 'running', 'current' => ['phase' => 'creating']],
            'run-1',
            'lease-1',
        );

        if ($pollAttempt > 0) {
            DB::table('publish_groups')
                ->where('subject_type', 'post')
                ->where('subject_id', $post->getKey())
                ->update(['poll_attempt' => $pollAttempt]);
        }
    }

    private function groupRow(Post $post): object
    {
        return DB::table('publish_groups')
            ->where('subject_type', 'post')
            ->where('subject_id', $post->getKey())
            ->firstOrFail();
    }

    private function state(Post $post): PublishState
    {
        $workspace = $post->workspace()->firstOrFail();

        return new PublishState(
            PostsyncerConfig::fromWorkspace($workspace),
            $workspace,
            new PublishEventRecorder,
        );
    }

    /**
     * TRACER: one provider wait travels client signal -> row-backed counter ->
     * same-job release. The worker is freed for exactly the surfaced delay and
     * the publish is not failed or finalized on this path.
     */
    public function test_tracer_provider_wait_releases_same_job_with_delay(): void
    {
        $post = $this->runningPost();
        $this->checkpointRow($post, 0);

        // The Action-side seam advances the authoritative row counter before
        // it rethrows; release() itself cannot carry a mutated payload.
        $this->assertSame(1, $this->state($post)->incrementPollAttempt($post, 0, 1, 'run-1', 'lease-1', 1));
        $this->assertSame(1, $this->groupRow($post)->poll_attempt);

        $action = Mockery::mock(PublishPostAction::class);
        $action->shouldReceive('handle')->once()->andThrow(new PublishWaitException(delaySeconds: 30));

        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('release')->once()->with(30);
        $queueJob->shouldReceive('uuid')->andReturn('job-wait-1');
        $queueJob->shouldReceive('attempts')->andReturn(1);

        $job = new PublishPostJob($post, [], 'run-1');
        $job->setJob($queueJob);
        $job->handle($action);

        // No failed() path: the public state and the permanent suites' outcome
        // semantics are untouched, and no finalize event was emitted.
        $this->assertSame('running', $post->fresh()->publish_state);
        $this->assertSame(0, PublishEvent::query()->where('stage', 'finalize')->count());
        $this->assertSame(1, $this->groupRow($post)->poll_attempt);
    }

    public function test_a_throttled_provider_call_surfaces_a_wait_without_sleeping(): void
    {
        Sleep::fake();
        $workspace = Workspace::factory()->create();
        PostsyncerConfig::write($workspace, [
            'api_key' => 'test-api-key',
            'api_base' => 'https://postsyncer.com/api/v1',
        ]);
        Http::fake([
            'postsyncer.com/api/v1/workspaces' => Http::response(
                ['message' => 'Too Many Attempts.'],
                429,
                ['Retry-After' => '30'],
            ),
        ]);

        $client = new PostsyncerClient(
            PostsyncerConfig::fromWorkspace($workspace->refresh()),
            rateLimitWaitSeconds: PostsyncerClient::PUBLISH_RATE_LIMIT_WAIT_SECONDS,
            recorder: new PublishEventRecorder,
            workspaceId: $workspace->id,
        );

        try {
            $client->listWorkspaces();
            $this->fail('A throttle 429 must surface a narrow wait.');
        } catch (PublishWaitException $exception) {
            $this->assertSame(30, $exception->delaySeconds);
            $this->assertSame('provider_throttle', $exception->reason);
        }

        Http::assertSentCount(1);
        Sleep::assertSleptTimes(0);
        $waits = array_values(array_filter(
            $this->publishEventContexts(),
            static fn (array $context): bool => $context['stage'] === 'provider_http'
                && $context['payload']['waited_seconds'] !== null,
        ));
        $this->assertCount(1, $waits);
        $this->assertSame(30, $waits[0]['payload']['waited_seconds']);
    }

    public function test_job_keeps_the_application_cap_above_the_framework_attempt_ceiling(): void
    {
        $job = new PublishPostJob($this->runningPost(), [], 'run-1');

        $this->assertSame(20, $job->tries);
        $this->assertSame([10, 60, 300], $job->backoff);
        $this->assertFalse(class_exists('App\\Jobs\\WaitForPublishJob'));
    }
}
