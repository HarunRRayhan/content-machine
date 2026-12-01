<?php

namespace Tests\Unit\Support\Socialreins;

use App\Contracts\SocialreinsClientContract;
use App\Models\PublishEvent;
use App\Models\SocialreinsGroup;
use App\Models\Workspace;
use App\Support\Observability\PublishEventRecorder;
use App\Support\Postsyncer\PublishWaitException;
use App\Support\Socialreins\SocialreinsClient;
use App\Support\Socialreins\SocialreinsClientFactory;
use App\Support\Socialreins\SocialreinsConfig;
use App\Support\Socialreins\SocialreinsException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Tests\Concerns\FakesPublishChannel;
use Tests\Support\FakesPublicDns;
use Tests\TestCase;

/**
 * PUB-03: SocialReins gets the same two global buckets behind its Phase 2
 * contract. All calls remain interface-faked at the HTTP layer; the client is
 * constructed directly so the sync/reconcile discriminator stays internal.
 */
class SocialreinsClientBucketTest extends TestCase
{
    use FakesPublicDns;
    use FakesPublishChannel;
    use RefreshDatabase;

    private const URL = 'https://brain.test/v1/post-groups';

    private const FROZEN_NOW = '2026-11-30 12:00:00';

    protected function setUp(): void
    {
        parent::setUp();

        $this->resolveHostsTo();
        $this->fakePublishChannel();
        Carbon::setTestNow(Carbon::parse(self::FROZEN_NOW, 'UTC'));
        Cache::flush();
        Sleep::fake();
    }

    protected function tearDown(): void
    {
        Sleep::fake(false);
        Carbon::setTestNow();
        Cache::flush();

        parent::tearDown();
    }

    private function config(Workspace $workspace): SocialreinsConfig
    {
        SocialreinsConfig::write($workspace, [
            'base_url' => 'https://brain.test/v1',
            'default_language' => 'english',
            'languages' => [
                'english' => ['set_id' => '11111111-1111-4111-8111-111111111111', 'token' => 'sr_set_live_english'],
            ],
        ]);

        return SocialreinsConfig::fromWorkspace($workspace->refresh());
    }

    private function client(Workspace $workspace, ?int $rateLimitWaitSeconds = null, ?PublishEventRecorder $recorder = null): SocialreinsClient
    {
        return new SocialreinsClient(
            $this->config($workspace),
            'english',
            $recorder,
            $workspace->id,
            $rateLimitWaitSeconds,
        );
    }

    public function test_socialreins_publish_reserve_is_not_consumed_by_sync_burst(): void
    {
        $workspace = Workspace::factory()->create();
        $sync = $this->client($workspace, 0);
        $publish = $this->client($workspace);

        for ($slot = 0; $slot < SocialreinsClient::SYNC_BUCKET_LIMIT; $slot++) {
            $this->assertTrue($sync->reserveBucketSlot());
        }
        $this->assertFalse($sync->reserveBucketSlot());

        for ($slot = 0; $slot < SocialreinsClient::PUBLISH_BUCKET_LIMIT; $slot++) {
            $this->assertTrue($publish->reserveBucketSlot(), 'publish slot '.($slot + 1).' stays reserved');
        }
        $this->assertFalse($publish->reserveBucketSlot());

        $this->assertSame(SocialreinsClient::SYNC_BUCKET_LIMIT, Cache::get('socialreins:sync')['count']);
        $this->assertSame(SocialreinsClient::PUBLISH_BUCKET_LIMIT, Cache::get('socialreins:publish')['count']);
    }

    public function test_socialreins_bucket_wait_floor_is_one_second_and_no_sleep(): void
    {
        $client = $this->client(Workspace::factory()->create());

        $this->assertSame(1, $client->retryDelaySecondsFor(0));
        $this->assertSame(1, $client->retryDelaySecondsFor(1));
        $this->assertSame(9, $client->retryDelaySecondsFor(9));
        $this->assertSame(1, $client->retryDelaySecondsFor(null));
        Sleep::assertSleptTimes(0);
    }

    public function test_socialreins_buckets_are_global_and_do_not_change_contract(): void
    {
        $workspace = Workspace::factory()->create();
        $client = $this->client($workspace);
        $this->assertTrue($client->reserveBucketSlot());

        $this->assertTrue(Cache::has('socialreins:publish'));
        $this->assertFalse(Cache::has('socialreins:sync'));
        $state = Cache::get('socialreins:publish');
        $this->assertSame(['window', 'count'], array_keys($state));
        $this->assertSame(Carbon::parse(self::FROZEN_NOW, 'UTC')->getTimestamp(), $state['window']);

        // The Phase 2 contract signature is untouched: no bucket argument was
        // added to forLanguage().
        $method = new \ReflectionMethod(SocialreinsClientContract::class, 'forLanguage');
        $this->assertSame(
            ['config', 'language', 'recorder', 'workspaceId'],
            array_map(fn (\ReflectionParameter $p): string => $p->name, $method->getParameters()),
        );
    }

    public function test_socialreins_bucket_wait_does_not_write_results(): void
    {
        $workspace = Workspace::factory()->create();
        $client = $this->client($workspace, null, new PublishEventRecorder);
        Http::fake();

        for ($slot = 0; $slot < SocialreinsClient::PUBLISH_BUCKET_LIMIT; $slot++) {
            $client->reserveBucketSlot();
        }

        try {
            $client->createGroup('key-1', '{"x":1}');
            $this->fail('Expected the exhausted bucket to surface a retryable wait.');
        } catch (PublishWaitException $exception) {
            $this->assertSame('bucket_exhausted', $exception->reason);
            $this->assertSame(60, $exception->delaySeconds);
        }

        // The sync discriminator keeps its original retryable exception.
        $sync = $this->client($workspace, 0);
        for ($slot = 0; $slot < SocialreinsClient::SYNC_BUCKET_LIMIT; $slot++) {
            $sync->reserveBucketSlot();
        }

        try {
            $sync->createGroup('key-sync', '{"x":1}');
            $this->fail('The sync bucket must stay zero-wait.');
        } catch (SocialreinsException $exception) {
            $this->assertSame(429, $exception->status);
            $this->assertSame('rate_limit_bucket_exhausted', $exception->errorCode);
            $this->assertSame(60, $exception->retryAfter);
        }

        Http::assertNothingSent();
        Sleep::assertSleptTimes(0);
        $this->assertSame(0, SocialreinsGroup::query()->count());

        $events = array_values(array_filter(
            $this->publishEventContexts(),
            fn (array $context): bool => $context['stage'] === 'provider_http',
        ));
        $this->assertCount(1, $events);
        $this->assertSame(429, $events[0]['payload']['status']);
        $this->assertSame(60, $events[0]['payload']['waited_seconds']);
        $this->assertSame(1, PublishEvent::query()->where('stage', 'provider_http')->count());
    }

    public function test_group_reads_still_work_through_for_language_with_fake_client(): void
    {
        $workspace = Workspace::factory()->create();
        $client = (new SocialreinsClientFactory)->forLanguage($this->config($workspace), 'english');

        Http::fake([
            self::URL.'/group-1' => Http::response([
                'group_id' => 'group-1',
                'posts' => [],
                'expected_targets' => 0,
            ], 200),
        ]);

        $group = $client->group('group-1');

        $this->assertSame('group-1', $group['group_id']);
        $this->assertSame([], $group['posts']);
        $this->assertSame(0, $group['expected_targets']);
        $this->assertSame(1, Cache::get('socialreins:publish')['count']);
    }
}
