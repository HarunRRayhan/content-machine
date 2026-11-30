<?php

namespace Tests\Unit\Jobs;

use App\Actions\Postsyncer\PublishPostAction;
use App\Data\Observability\PublishEventData;
use App\Jobs\PublishPostJob;
use App\Models\Post;
use App\Models\PublishEvent;
use App\Models\Workspace;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PostsyncerClient;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\PostsyncerException;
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

    /**
     * Both sides of the pinned 12 × 30s assumption: poll 12 is still a live
     * wait and the job re-releases; the checkpoint stays running.
     */
    public function test_poll_cap_twelve_still_releases_with_the_surfaced_delay(): void
    {
        $this->assertSame(12, PublishState::pollAttemptCap());
        $post = $this->runningPost();
        $this->checkpointRow($post, PublishState::pollAttemptCap() - 1);

        $poll = $this->state($post)->incrementPollAttempt($post, 0, 1, 'run-1', 'lease-1', 12);

        $this->assertSame(PublishState::pollAttemptCap(), $poll);
        $this->assertSame('running', $this->groupRow($post)->state);

        $action = Mockery::mock(PublishPostAction::class);
        $action->shouldReceive('handle')->once()->andThrow(new PublishWaitException(delaySeconds: 30));

        $queueJob = Mockery::mock(Job::class);
        $queueJob->shouldReceive('release')->once()->with(30);
        $queueJob->shouldReceive('uuid')->andReturn('job-cap-12');
        $queueJob->shouldReceive('attempts')->andReturn(12);

        $job = new PublishPostJob($post, [], 'run-1');
        $job->setJob($queueJob);
        $job->handle($action);

        $this->assertSame(0, PublishEvent::query()->where('stage', 'outcome')->count());
    }

    /**
     * Poll 13 is the first over the cap: the GROUP becomes uncertain, the
     * subject's public state is untouched, and there is no automatic reconcile.
     */
    public function test_poll_cap_thirteen_marks_the_checkpoint_uncertain_without_a_public_flip(): void
    {
        $post = $this->runningPost();
        $this->checkpointRow($post, PublishState::pollAttemptCap());

        $state = $this->state($post);
        $poll = $state->incrementPollAttempt($post, 0, 1, 'run-1', 'lease-1', 13);

        $this->assertSame(PublishState::pollAttemptCap() + 1, $poll);
        $this->assertTrue($state->markCheckpointUncertain($post, 0, 1, 'run-1', 'lease-1'));
        $this->assertSame('uncertain', $this->groupRow($post)->state);
        $this->assertSame('running', $post->fresh()->publish_state);
        $this->assertSame(0, PublishEvent::query()->where('stage', 'finalize')->count());
    }

    /**
     * A missing or corrupt counter never resets to zero (D-05 fail closed).
     */
    public function test_fail_closed_on_a_missing_or_corrupt_poll_counter(): void
    {
        $verbatim = 'PostSyncer publish progress is invalid. Reconcile the post before retrying.';
        $post = $this->runningPost();

        try {
            $this->state($post)->incrementPollAttempt($post, 0, 1, 'run-1', 'lease-1');
            $this->fail('A missing counter row must fail closed.');
        } catch (PostsyncerException $exception) {
            $this->assertSame($verbatim, $exception->getMessage());
        }

        $this->checkpointRow($post, 0);
        DB::table('publish_groups')
            ->where('subject_id', $post->getKey())
            ->update(['poll_attempt' => -1]);

        try {
            $this->state($post)->incrementPollAttempt($post, 0, 1, 'run-1', 'lease-1');
            $this->fail('A corrupt counter must fail closed.');
        } catch (PostsyncerException $exception) {
            $this->assertSame($verbatim, $exception->getMessage());
        }

        $this->assertSame(-1, (int) $this->groupRow($post)->poll_attempt);
        $this->assertSame('running', $post->fresh()->publish_state);
    }

    /**
     * One recorder seam for the uncertain outcome: correlation ids survive and
     * no provider credential or response body leaks into the payload (T-3-08).
     */
    public function test_uncertain_outcome_event_is_correlated_and_whitelisted(): void
    {
        $post = $this->runningPost();
        (new PublishEventRecorder)->record(new PublishEventData(
            workspaceId: $post->workspace_id,
            publishableType: $post::class,
            publishableId: (int) $post->getKey(),
            stage: 'outcome',
            jobId: 'job-cap-13',
            operationId: 'operation-wait',
            runToken: 'run-1',
            provider: 'postsyncer',
            payload: [
                'outcome' => 'uncertain',
                'reason' => 'poll_cap_reached',
                'poll_attempt' => PublishState::pollAttemptCap() + 1,
            ],
        ));

        $event = PublishEvent::query()->where('stage', 'outcome')->firstOrFail();
        $this->assertSame('job-cap-13', $event->job_id);
        $this->assertSame('operation-wait', $event->operation_id);
        $this->assertSame('run-1', $event->run_token);
        $this->assertSame($post->getKey(), $event->publishable_id);
        $this->assertSame('uncertain', $event->payload['outcome']);
        $serialized = json_encode($event->toArray());
        $this->assertStringNotContainsString('test-api-key', (string) $serialized);
        $this->assertStringNotContainsString('Retry-After', (string) $serialized);
    }
}
