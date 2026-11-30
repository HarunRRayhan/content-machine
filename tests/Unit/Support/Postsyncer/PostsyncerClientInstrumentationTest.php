<?php

namespace Tests\Unit\Support\Postsyncer;

use App\Models\PublishEvent;
use App\Models\Workspace;
use App\Support\LinkResolution\PublicUrlGuard;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PostsyncerClient;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Postsyncer\PostsyncerException;
use App\Support\Postsyncer\PublishWaitException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\FakesPublishChannel;
use Tests\TestCase;

class PostsyncerClientInstrumentationTest extends TestCase
{
    use FakesPublishChannel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->instance(
            PublicUrlGuard::class,
            new PublicUrlGuard(fn (): array => [['ip' => '142.250.0.1']]),
        );
        $this->fakePublishChannel();
    }

    private function instrumentedClient(Workspace $workspace): PostsyncerClient
    {
        PostsyncerConfig::write($workspace, [
            'api_key' => 'test-api-key',
            'api_base' => 'https://postsyncer.com/api/v1',
        ]);

        return new PostsyncerClient(
            PostsyncerConfig::fromWorkspace($workspace->refresh()),
            rateLimitWaitSeconds: PostsyncerClient::PUBLISH_RATE_LIMIT_WAIT_SECONDS,
            recorder: new PublishEventRecorder,
            workspaceId: $workspace->id,
        );
    }

    /**
     * OBS-01 / ASVS V7: every provider_http event — log context and DB row —
     * carries exactly status/path/provider/waited_seconds, never the API key
     * nor any faked response body text.
     *
     * @param  list<array<string, mixed>>  $events
     */
    private function assertProviderHttpPayloadIsWhitelisted(array $events, string $responseBody): void
    {
        $rows = PublishEvent::query()->orderBy('id')->get();
        $serialized = (string) json_encode($events).(string) json_encode($rows->toArray());
        $this->assertStringNotContainsString('test-api-key', $serialized);
        $this->assertStringNotContainsString($responseBody, $serialized);

        foreach ($events as $event) {
            $keys = array_keys($event['payload']);
            sort($keys);
            $this->assertSame(['path', 'provider', 'status', 'waited_seconds'], $keys);
        }
    }

    /**
     * D-14/T-3-08: a throttled request emits the raw 429 outcome event and a
     * surfaced-wait event before throwing the narrow wait signal. No worker
     * sleeps and no in-client resend; the same job re-releases with the delay.
     */
    public function test_a_429_wait_emits_a_provider_http_event_with_waited_seconds(): void
    {
        Sleep::fake();
        $workspace = Workspace::factory()->create();
        $client = $this->instrumentedClient($workspace);
        Http::fake([
            'postsyncer.com/api/v1/media/upload/url' => Http::response(['message' => 'Too Many Attempts.'], 429),
        ]);

        try {
            $client->uploadFromUrls(15211, ['https://example.com/a.png']);
            $this->fail('A throttle 429 must surface a narrow wait.');
        } catch (PublishWaitException $exception) {
            $this->assertSame(1, $exception->delaySeconds);
        }

        Http::assertSentCount(1);
        Sleep::assertSleptTimes(0);

        $events = array_values(array_filter(
            $this->publishEventContexts(),
            fn (array $context): bool => $context['stage'] === 'provider_http',
        ));

        // One raw 429 outcome event (waited null) and one surfaced-wait event
        // (the whole-second release delay), in that order.
        $this->assertCount(2, $events);
        $this->assertSame(429, $events[0]['payload']['status']);
        $this->assertNull($events[0]['payload']['waited_seconds']);
        $this->assertSame('/media/upload/url', $events[0]['payload']['path']);
        $this->assertSame(429, $events[1]['payload']['status']);
        $this->assertSame(1, $events[1]['payload']['waited_seconds']);
        $this->assertSame('postsyncer', $events[1]['provider']);
        $this->assertSame($workspace->id, $events[1]['workspace_id']);
        $this->assertNull($events[1]['publishable_type']);
        $this->assertNull($events[1]['publishable_id']);

        $this->assertSame(2, PublishEvent::query()->where('stage', 'provider_http')->count());

        $this->assertProviderHttpPayloadIsWhitelisted($events, 'Too Many Attempts.');
    }

    /**
     * A 5xx response emits the provider_http event with the actual status
     * before the exception propagates unchanged.
     */
    public function test_a_5xx_response_emits_a_provider_http_event_with_the_actual_status(): void
    {
        $workspace = Workspace::factory()->create();
        $client = $this->instrumentedClient($workspace);
        Http::fake([
            'postsyncer.com/api/v1/workspaces' => Http::response(['message' => 'boom'], 500),
        ]);

        try {
            $client->listWorkspaces();
            $this->fail('Expected the 500 to throw.');
        } catch (PostsyncerException $exception) {
            $this->assertSame(500, $exception->getCode());
        }

        $this->assertSame(['provider_http'], $this->publishEventStages());
        $event = $this->publishEventContexts()[0];
        $this->assertSame(500, $event['payload']['status']);
        $this->assertNull($event['payload']['waited_seconds']);
        $this->assertSame('/workspaces', $event['payload']['path']);

        $this->assertProviderHttpPayloadIsWhitelisted([$event], 'boom');
    }

    /**
     * A connection timeout emits the provider_http event with status 0 and
     * no waited seconds before the exception propagates unchanged.
     */
    public function test_a_connection_timeout_emits_a_provider_http_event_with_status_zero(): void
    {
        $workspace = Workspace::factory()->create();
        $client = $this->instrumentedClient($workspace);
        Http::fake([
            'postsyncer.com/*' => fn () => throw new ConnectionException('cURL error 28'),
        ]);

        try {
            $client->listWorkspaces();
            $this->fail('Expected the connection failure to throw.');
        } catch (PostsyncerException $exception) {
            $this->assertSame(0, $exception->getCode());
            $this->assertStringContainsString('Could not reach PostSyncer', $exception->getMessage());
        }

        $this->assertSame(['provider_http'], $this->publishEventStages());
        $event = $this->publishEventContexts()[0];
        $this->assertSame(0, $event['payload']['status']);
        $this->assertNull($event['payload']['waited_seconds']);

        $this->assertProviderHttpPayloadIsWhitelisted([$event], 'cURL error 28');
    }

    /**
     * A client without the recorder (every unmodified call site) emits
     * nothing — the nullsafe guard short-circuits.
     */
    public function test_a_client_without_a_recorder_emits_no_events(): void
    {
        $workspace = Workspace::factory()->create();
        PostsyncerConfig::write($workspace, [
            'api_key' => 'test-api-key',
            'api_base' => 'https://postsyncer.com/api/v1',
        ]);
        $client = new PostsyncerClient(PostsyncerConfig::fromWorkspace($workspace->refresh()));
        Http::fake([
            'postsyncer.com/api/v1/workspaces' => Http::response(['message' => 'boom'], 500),
        ]);

        try {
            $client->listWorkspaces();
            $this->fail('Expected the 500 to throw.');
        } catch (PostsyncerException) {
            // Behavior unchanged for unmodified call sites.
        }

        $this->assertSame([], $this->publishEventStages());
        $this->assertSame(0, PublishEvent::query()->count());
    }
}
