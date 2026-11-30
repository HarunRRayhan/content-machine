<?php

namespace App\Actions\Accounts;

use App\Actions\Notifications\QueueTelegramNotificationAction;
use App\Actions\Notifications\TelegramNotificationKeyConflict;
use App\Actions\Notifications\TelegramNotificationsUnavailable;
use App\Data\Notifications\CreateTelegramNotificationData;
use App\Models\AccountAlert;
use App\Models\TelegramBotConfig;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Sends one account alert through the workspace's Telegram bot, to every member linked to it,
 * by the existing durable outbox (never the Bot API directly).
 */
class NotifyAccountAlertAction
{
    public function __construct(private readonly QueueTelegramNotificationAction $queue) {}

    /** @return int how many messages were queued (0 when nobody is reachable on Telegram) */
    public function handle(AccountAlert $alert): int
    {
        $config = TelegramBotConfig::query()->where('workspace_id', $alert->workspace_id)->first();

        if ($config === null || ! $config->isConnected()) {
            return 0;
        }

        // The key is per incident and severity: a later escalation sends again, a retry does not.
        $data = new CreateTelegramNotificationData(
            key: "account-alert:{$alert->id}:{$alert->first_seen_at->timestamp}:{$alert->severity}",
            text: $alert->message(),
        );
        $queued = 0;

        foreach ($config->links()->with('user')->get() as $link) {
            if ($link->user === null) {
                continue;
            }

            try {
                $this->queue->handle($alert->workspace, $link->user, $data);
                $queued++;
            } catch (TelegramNotificationsUnavailable|TelegramNotificationKeyConflict|AuthorizationException) {
                // Not reachable now: the next check tries again, and the key keeps a retry from duplicating.
            }
        }

        return $queued;
    }
}
