<?php

namespace Tests\Unit\Support\Postsyncer;

use App\Models\PublishEvent;
use App\Models\Workspace;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PostsyncerClient;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\PostsyncerException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\FakesPublishChannel;
use Tests\TestCase;

/**
 * PUB-03: the provider bucket is global, cache-backed and sits inside the
 * already-contracted client (D-13/D-15). A frozen clock keeps the 60-second
 * window open for the whole test so the reserve boundary is deterministic.
 */
class PostsyncerClientBucketTest extends TestCase
{
    use FakesPublishChannel;
    use RefreshDatabase;

    private const FROZEN_NOW = '2026-11-30 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse(self::FROZEN_NOW, 'UTC'));
        Cache::flush();
        Http::fake();
        Sleep::fake();
        $this->fakePublishChannel();
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        Carbon::setTestNow();
        Cache::flush();

        parent::tearDown();
    }

    private function client(Workspace $workspace, int $rateLimitWaitSeconds, ?PublishEventRecorder $recorder = null): PostsyncerClient
    {
        PostsyncerConfig::write($workspace, [
            'api_key' => 'test-api-key',
            'api_base' => 'https://postsyncer.com/api/v1',
        ]);

        return new PostsyncerClient(
            PostsyncerConfig::fromWorkspace($workspace->refresh()),
            rateLimitWaitSeconds: $rateLimitWaitSeconds,
            recorder: $recorder,
            workspaceId: $workspace->id,
        );
    }

    private function publishClient(Workspace $workspace, ?PublishEventRecorder $recorder = null): PostsyncerClient
    {
        return $this->client($workspace, PostsyncerClient::PUBLISH_RATE_LIMIT_WAIT_SECONDS, $recorder);
    }

    private function syncClient(Workspace $workspace): PostsyncerClient
    {
        return $this->client($workspace, 0);
    }

    public function test_tracer_publish_bucket_proceeds_at_limit_and_exposes_delay_over_limit(): void
    {
        $client = $this->publishClient(Workspace::factory()->create());

        for ($slot = 1; $slot <= PostsyncerClient::PUBLISH_BUCKET_LIMIT; $slot++) {
            $this->assertTrue($client->reserveBucketSlot(), "publish slot {$slot} must be available");
        }

        // The 37th call is over the reserved share: no slot, no worker sleep.
        $this->assertFalse($client->reserveBucketSlot());
        $this->assertSame(1, $client->retryDelaySecondsFor(0));
        $this->assertSame(1, $client->retryDelaySecondsFor(1));
        $this->assertSame(7, $client->retryDelaySecondsFor(7));
        $this->assertSame(1, $client->retryDelaySecondsFor(null));
        Sleep::assertSleptTimes(0);
    }

    public function test_publish_call_at_the_reserved_limit_still_reaches_the_provider(): void
    {
        $workspace = Workspace::factory()->create();
        $client = $this->publishClient($workspace);

        for ($slot = 1; $slot < PostsyncerClient::PUBLISH_BUCKET_LIMIT; $slot++) {
            $this->assertTrue($client->reserveBucketSlot());
        }

        Http::fake(['postsyncer.com/api/v1/workspaces' => Http::response(['data' => []], 200)]);

        $this->assertSame([], $client->listWorkspaces());
        Http::assertSentCount(1);
        // The outbound call consumed the final reserved slot.
        $this->assertFalse($client->reserveBucketSlot());
    }

    public function test_over_limit_publish_call_surfaces_a_retryable_wait_without_a_worker_sleep(): void
    {
        $workspace = Workspace::factory()->create();
        $client = $this->publishClient($workspace, new PublishEventRecorder);

        for ($slot = 0; $slot < PostsyncerClient::PUBLISH_BUCKET_LIMIT; $slot++) {
            $this->assertTrue($client->reserveBucketSlot());
        }

        try {
            $client->listWorkspaces();
            $this->fail('Expected the exhausted bucket to surface a retryable wait.');
        } catch (PostsyncerException $exception) {
            $this->assertSame(429, $exception->getCode());
            $this->assertTrue($exception->retryable);
            $this->assertSame(60, $exception->retryAfter);
            $this->assertFalse($exception->responseReceived);
            $this->assertFalse($exception->safeToRetry);
        }

        Http::assertNothingSent();
        Sleep::assertSleptTimes(0);

        $events = array_values(array_filter(
            $this->publishEventContexts(),
            fn (array $context): bool => $context['stage'] === 'provider_http',
        ));
        $this->assertCount(1, $events);
        $this->assertSame(429, $events[0]['payload']['status']);
        $this->assertSame(60, $events[0]['payload']['waited_seconds']);
        $this->assertSame('/workspaces', $events[0]['payload']['path']);
        $this->assertSame('postsyncer', $events[0]['provider']);
        $this->assertSame(1, PublishEvent::query()->where('stage', 'provider_http')->count());
    }

    public function test_sync_burst_does_not_reduce_publish_allowance(): void
    {
        $workspace = Workspace::factory()->create();
        $sync = $this->syncClient($workspace);
        $publish = $this->publishClient($workspace);

        for ($slot = 1; $slot <= PostsyncerClient::SYNC_BUCKET_LIMIT; $slot++) {
            $this->assertTrue($sync->reserveBucketSlot(), "sync slot {$slot} must be available");
        }
        $this->assertFalse($sync->reserveBucketSlot(), 'sync bucket must be exhausted at 24');

        // The publish reserve was never touched by the sync burst.
        for ($slot = 1; $slot <= PostsyncerClient::PUBLISH_BUCKET_LIMIT; $slot++) {
            $this->assertTrue($publish->reserveBucketSlot(), "publish slot {$slot} must still be available");
        }
        $this->assertFalse($publish->reserveBucketSlot());

        $this->assertTrue(Cache::has('postsyncer:sync'));
        $this->assertTrue(Cache::has('postsyncer:publish'));
        $this->assertSame(
            PostsyncerClient::SYNC_BUCKET_LIMIT,
            Cache::get('postsyncer:sync')['count'],
        );
        $this->assertSame(
            PostsyncerClient::PUBLISH_BUCKET_LIMIT,
            Cache::get('postsyncer:publish')['count'],
        );
    }

    public function test_publish_reservation_succeeds_while_sync_is_exhausted(): void
    {
        $workspace = Workspace::factory()->create();
        $sync = $this->syncClient($workspace);
        $publish = $this->publishClient($workspace);

        for ($slot = 0; $slot < PostsyncerClient::SYNC_BUCKET_LIMIT; $slot++) {
            $sync->reserveBucketSlot();
        }

        $this->assertFalse($sync->reserveBucketSlot());
        $this->assertTrue($publish->reserveBucketSlot());
        Sleep::assertSleptTimes(0);
    }

    public function test_bucket_counters_reset_on_window_rollover(): void
    {
        $sync = $this->syncClient(Workspace::factory()->create());

        for ($slot = 0; $slot < PostsyncerClient::SYNC_BUCKET_LIMIT; $slot++) {
            $this->assertTrue($sync->reserveBucketSlot());
        }
        $this->assertFalse($sync->reserveBucketSlot());

        Carbon::setTestNow(Carbon::parse(self::FROZEN_NOW, 'UTC')->addSeconds(61));

        $this->assertTrue($sync->reserveBucketSlot(), 'a new fixed window starts with a fresh allowance');
    }

    public function test_bucket_keys_are_global_and_contain_no_workspace_or_credential(): void
    {
        $workspace = Workspace::factory()->create();
        $client = $this->publishClient($workspace);
        $this->assertTrue($client->reserveBucketSlot());

        $this->assertTrue(Cache::has('postsyncer:publish'));
        $this->assertFalse(Cache::has('postsyncer:sync'));
        $state = Cache::get('postsyncer:publish');
        // The counter stores only a window and a count: no workspace id,
        // credential or language token can be part of the global key or value.
        $this->assertSame(['window', 'count'], array_keys($state));
        $this->assertSame(1, $state['count']);
        $this->assertSame(Carbon::parse(self::FROZEN_NOW, 'UTC')->getTimestamp(), $state['window']);
    }
}
