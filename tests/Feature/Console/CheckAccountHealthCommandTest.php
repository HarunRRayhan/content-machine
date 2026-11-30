<?php

namespace Tests\Feature\Console;

use App\Actions\Accounts\NotifyAccountAlertAction;
use App\Models\AccountAlert;
use App\Models\TelegramBotConfig;
use App\Models\TelegramBotLink;
use App\Models\TelegramOutboundMessage;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Socialreins\SocialreinsConfig;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\FakesPublicDns;
use Tests\TestCase;

class CheckAccountHealthCommandTest extends TestCase
{
    use FakesPublicDns, RefreshDatabase;

    private const SET = '11111111-1111-4111-8111-111111111111';

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resolveHostsTo();
        Queue::fake();

        $this->workspace = Workspace::factory()->create(['settings' => []]);
        PostsyncerConfig::write($this->workspace, [
            'api_key' => 'k',
            'languages' => ['bangla' => ['workspace_id' => '15211', 'platforms' => []]],
        ]);
        SocialreinsConfig::write($this->workspace, [
            'base_url' => 'https://brain.test/v1',
            'languages' => ['bangla' => ['set_id' => self::SET, 'token' => 'sr-token']],
        ]);

        $owner = User::factory()->create();
        DB::table('team_user')->insert([
            'team_id' => $this->workspace->team_id, 'user_id' => $owner->id, 'role' => 'member',
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $config = TelegramBotConfig::factory()->connected()->create(['workspace_id' => $this->workspace->id]);
        TelegramBotLink::factory()->create([
            'telegram_bot_config_id' => $config->id, 'user_id' => $owner->id, 'telegram_user_id' => 42,
        ]);
    }

    /** @param  array<string, mixed>  $tiktok */
    private function fakeProviders(array $tiktok = [], string $socialreinsStatus = 'ok'): void
    {
        // Http::fake() keeps earlier stubs first: start a fresh factory so each call replaces the last.
        $this->app->forgetInstance(Factory::class);
        Http::clearResolvedInstance(Factory::class);

        $account = array_merge([
            'id' => 3508, 'workspace_id' => 15211, 'platform' => 'tiktok', 'username' => 'harunrrayhan',
            'has_expired' => false, 'needs_reconnect' => false, 'reconnect_reason' => null, 'sign_in_ends_at' => null,
        ], $tiktok);

        Http::fake([
            'postsyncer.com/api/v1/workspaces' => Http::response(['data' => [['id' => 15211, 'name' => 'Bengali - @HarunRRayhan', 'accounts' => []]]]),
            'postsyncer.com/api/v1/accounts' => Http::response(['data' => [
                $account,
                // A third workspace on the same key is not CM's: never alerted.
                [...$account, 'id' => 1, 'workspace_id' => 42761, 'needs_reconnect' => true],
            ]]),
            'brain.test/v1/connections' => Http::response([
                ['id' => 'c1', 'provider' => 'bluesky', 'handle' => 'harunrrayhan.bsky.social', 'status' => $socialreinsStatus],
            ]),
        ]);
    }

    public function test_healthy_accounts_raise_no_alert(): void
    {
        $this->fakeProviders();

        $this->artisan('accounts:check-health')->assertSuccessful();

        $this->assertSame(0, AccountAlert::query()->count());
        $this->assertSame(0, TelegramOutboundMessage::query()->count());
    }

    public function test_a_needs_reconnect_account_alerts_once_and_names_account_workspace_and_link(): void
    {
        $this->fakeProviders(['needs_reconnect' => true, 'reconnect_reason' => 'Refresh token is invalid or expired.']);

        $this->artisan('accounts:check-health')->assertSuccessful();
        $this->artisan('accounts:check-health')->assertSuccessful();

        $alert = AccountAlert::query()->sole();
        $this->assertSame('postsyncer:3508', $alert->account_key);
        $this->assertSame(AccountAlert::RECONNECT, $alert->severity);
        $this->assertNotNull($alert->notified_at);
        foreach (['Tiktok @harunrrayhan', 'Bengali - @HarunRRayhan', 'PostSyncer', 'Refresh token is invalid or expired', 'https://app.postsyncer.com/accounts'] as $part) {
            $this->assertStringContainsString($part, $alert->message());
        }
        $this->assertSame(1, TelegramOutboundMessage::query()->count());
    }

    public function test_recovery_closes_the_alert_and_a_return_is_a_new_incident(): void
    {
        $this->fakeProviders(['needs_reconnect' => true]);
        $this->artisan('accounts:check-health');

        $this->fakeProviders();
        $this->artisan('accounts:check-health');
        $this->assertNotNull(AccountAlert::query()->sole()->resolved_at);
        $this->assertSame(0, AccountAlert::query()->open()->count());

        $this->travel(1)->minute();
        $this->fakeProviders(['needs_reconnect' => true]);
        $this->artisan('accounts:check-health');

        $alert = AccountAlert::query()->sole();
        $this->assertNull($alert->resolved_at);
        $this->assertSame(2, TelegramOutboundMessage::query()->count());
    }

    public function test_socialreins_reconnect_status_alerts(): void
    {
        $this->fakeProviders(socialreinsStatus: 'reconnect');

        $this->artisan('accounts:check-health');

        $alert = AccountAlert::query()->sole();
        $this->assertSame('socialreins:c1', $alert->account_key);
        $this->assertStringContainsString('Bluesky @harunrrayhan.bsky.social', $alert->message());
        $this->assertStringContainsString('Bangla (SocialReins)', $alert->message());
        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://brain.test/v1/connections' && $request->method() === 'GET');
    }

    public function test_an_expiring_account_warns_and_escalates_once_when_it_dies(): void
    {
        $this->fakeProviders(['sign_in_ends_at' => now()->addDays(3)->toIso8601String()]);
        $this->artisan('accounts:check-health');
        $this->assertSame(AccountAlert::EXPIRING, AccountAlert::query()->sole()->severity);

        $this->fakeProviders(['needs_reconnect' => true]);
        $this->artisan('accounts:check-health');
        $this->artisan('accounts:check-health');

        $this->assertSame(AccountAlert::RECONNECT, AccountAlert::query()->sole()->severity);
        $this->assertSame(2, TelegramOutboundMessage::query()->count());
    }

    public function test_an_unreadable_provider_leaves_open_alerts_alone(): void
    {
        $this->fakeProviders(['needs_reconnect' => true]);
        $this->artisan('accounts:check-health');

        Http::fake(['*' => Http::response(['message' => 'down'], 500)]);
        $this->artisan('accounts:check-health')->assertSuccessful();

        $this->assertNull(AccountAlert::query()->sole()->resolved_at);
    }

    public function test_an_over_long_provider_value_is_clipped_and_does_not_stop_the_run(): void
    {
        $this->fakeProviders(['needs_reconnect' => true, 'id' => str_repeat('9', 400), 'username' => str_repeat('h', 400), 'platform' => str_repeat('p', 400)]);

        $this->artisan('accounts:check-health')->assertSuccessful();

        $alert = AccountAlert::query()->sole();
        $this->assertSame(255, mb_strlen($alert->handle));
        $this->assertSame(255, mb_strlen($alert->platform));
        $this->assertLessThanOrEqual(255, mb_strlen($alert->account_key));
    }

    public function test_a_workspace_that_fails_does_not_block_the_next_one(): void
    {
        $second = Workspace::factory()->create(['settings' => []]);
        PostsyncerConfig::write($second, [
            'api_key' => 'k2',
            'languages' => ['bangla' => ['workspace_id' => '15211', 'platforms' => []]],
        ]);
        $this->fakeProviders(['needs_reconnect' => true]);
        $calls = 0;
        $this->mock(NotifyAccountAlertAction::class, function ($mock) use (&$calls): void {
            $mock->shouldReceive('handle')->andReturnUsing(function () use (&$calls): int {
                if (++$calls === 1) {
                    throw new RuntimeException('boom');
                }

                return 1;
            });
        });

        $this->artisan('accounts:check-health')->assertSuccessful();

        $this->assertSame(2, $calls);
        $this->assertSame(1, AccountAlert::query()->where('workspace_id', $second->id)->whereNotNull('notified_at')->count());
    }

    public function test_it_never_writes_to_a_provider(): void
    {
        $this->fakeProviders(['needs_reconnect' => true]);

        $this->artisan('accounts:check-health');

        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
    }
}
