<?php

namespace Tests\Feature;

use App\Actions\Observability\BuildPublishObservabilityAction;
use App\Jobs\PublishPostJob;
use App\Models\Post;
use App\Models\PublishEvent;
use App\Models\TelegramBotConfig;
use App\Models\TelegramBotLink;
use App\Models\TelegramOutboundMessage;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Concerns\FakesPublishChannel;
use Tests\TestCase;

class PublishExhaustionObservabilityTest extends TestCase
{
    use FakesPublishChannel;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->fakePublishChannel();
    }

    /**
     * WR-03 end-to-end proof: queue exhaustion -> terminal finalize(failed)
     * row -> success-rate failure bucket -> exactly one exhausted outbox alert.
     */
    public function test_exhausted_publish_emits_terminal_event_counts_as_failed_and_alerts_the_operator(): void
    {
        Queue::fake();
        $workspace = Workspace::factory()->create();
        $this->connectTelegramBot($workspace);

        $runToken = 'run-exhausted-e2e';
        $operationId = 'operation-e2e';
        $leaseId = 'a3f0c2b1-58b0-4be7-95c0-a1d2227d2f22';
        $post = Post::factory()->for($workspace)->create([
            'publish_state' => 'running',
            'publish_lease_id' => $leaseId,
            'publish_claimed_at' => now()->subSeconds(45),
            'publish_progress' => [
                'version' => 1,
                'operation_id' => $operationId,
                'run_token' => $runToken,
                'options' => [],
                'plan_hash' => null,
                'planned_groups' => [],
                'completed_groups' => [],
                'current' => null,
                'state' => 'running',
            ],
        ]);

        (new PublishPostJob($post, [], $runToken, $operationId, $leaseId))->failed(
            new RuntimeException('all tries exhausted'),
        );

        // (a) One terminal row for the exhausted run, fully correlated.
        $finalize = PublishEvent::query()
            ->where('publishable_type', Post::class)
            ->where('publishable_id', $post->getKey())
            ->where('stage', 'finalize')
            ->where('run_token', $runToken)
            ->firstOrFail();
        $this->assertSame('failed', $finalize->payload['outcome']);
        $this->assertSame($workspace->id, $finalize->workspace_id);
        $this->assertSame($operationId, $finalize->operation_id);
        $this->assertSame(1, PublishEvent::query()->where('stage', 'finalize')->count());

        // (b) The same row is the success-rate failure bucket (OBS-03).
        $metrics = (new BuildPublishObservabilityAction)->handle($workspace, '7');
        $this->assertSame(1, $metrics['attempts']);
        $this->assertSame(0, $metrics['succeeded']);
        $this->assertSame(1, $metrics['failed']);
        $this->assertSame(0, $metrics['rate']);

        // (c) The watchdog matches that row and queues exactly one alert.
        $this->assertSame(0, Artisan::call('postsyncer:watchdog'));

        $this->assertSame(1, TelegramOutboundMessage::query()->count());
        $row = TelegramOutboundMessage::query()->firstOrFail();
        $this->assertStringContainsString(
            sprintf('watchdog:exhausted:post:%d:', $post->getKey()),
            (string) $row->logical_key,
        );
    }

    /**
     * Provision the Telegram alert path as production does: the team owner
     * attached to team_user (CreateTeamAction), a connected bot, and the
     * owner-to-bot link. Mirrors PublishWatchdogCommandTest::connectTelegramBot().
     */
    private function connectTelegramBot(Workspace $workspace): User
    {
        $owner = $workspace->team->owner;
        DB::table('team_user')->insert([
            'team_id' => $workspace->team_id,
            'user_id' => $owner->id,
            'role' => 'owner',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $config = TelegramBotConfig::factory()->connected()->create(['workspace_id' => $workspace->id]);
        TelegramBotLink::factory()->create([
            'telegram_bot_config_id' => $config->id,
            'user_id' => $owner->id,
            'telegram_user_id' => 111222333,
        ]);

        return $owner;
    }
}
