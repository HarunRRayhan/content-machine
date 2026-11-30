<?php

namespace App\Actions\Accounts;

use App\Data\Accounts\AccountHealthData;
use App\Models\AccountAlert;
use App\Models\Workspace;
use App\Support\Postsyncer\PostsyncerClient;
use App\Support\Postsyncer\PostsyncerConfig;
use App\Support\Socialreins\SocialreinsClient;
use App\Support\Socialreins\SocialreinsConfig;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Reads every workspace's PostSyncer and SocialReins accounts (read-only calls), and keeps one
 * open AccountAlert per account that needs reconnecting or whose sign-in ends within a week.
 * An alert is sent once per incident (again only when it gets worse), and closes by itself
 * when the account is healthy again. A source that cannot be read leaves its alerts as they are.
 */
class CheckAccountHealthAction
{
    public function __construct(private readonly NotifyAccountAlertAction $notify) {}

    /** @return int alerts sent this run */
    public function handle(?CarbonImmutable $now = null): int
    {
        $now ??= CarbonImmutable::now();
        $sent = 0;

        foreach (Workspace::query()->get() as $workspace) {
            foreach ($this->checks($workspace) as $source => $read) {
                // One workspace or provider that fails (an unreadable provider, a row that will not
                // save) must never stop the others from being checked.
                try {
                    $sent += $this->reconcile($workspace, $source, $read(), $now);
                } catch (Throwable $exception) {
                    // Only the class: a provider message can echo request details.
                    Log::warning('Account health check skipped.', [
                        'workspace_id' => $workspace->id,
                        'source' => $source,
                        'error' => $exception::class,
                    ]);
                }
            }
        }

        return $sent;
    }

    /**
     * @return array<string, callable(): list<AccountHealthData>>
     */
    private function checks(Workspace $workspace): array
    {
        $checks = [];
        $postsyncer = PostsyncerConfig::fromWorkspace($workspace);

        if (SocialreinsConfig::postsyncerEnabled($workspace) && $postsyncer->isConfigured()) {
            $checks[AccountAlert::SOURCE_POSTSYNCER] = fn (): array => $this->postsyncerAccounts($postsyncer);
        }

        $socialreins = SocialreinsConfig::fromWorkspace($workspace);

        if ($socialreins->configuredLanguages() !== []) {
            $checks[AccountAlert::SOURCE_SOCIALREINS] = fn (): array => $this->socialreinsAccounts($socialreins);
        }

        return $checks;
    }

    /**
     * Only the Bangla and English PostSyncer workspaces CM publishes to; a third workspace on
     * the same key is ignored.
     *
     * @return list<AccountHealthData>
     */
    private function postsyncerAccounts(PostsyncerConfig $config): array
    {
        $client = new PostsyncerClient($config);
        $names = [];

        foreach ($client->listWorkspaces() as $row) {
            $names[$row['id']] = $row['name'];
        }

        $ids = array_filter(array_map(fn (string $language): ?string => $config->language($language)['workspace_id'], PostsyncerConfig::LANGUAGES));
        $unhealthy = [];

        foreach ($client->listAllAccounts() as $row) {
            $id = (string) ($row['workspace_id'] ?? '');

            if (in_array($id, $ids, true) && ($found = AccountHealthData::fromPostsyncer($row, $names[$id] ?? "workspace {$id}")) !== null) {
                $unhealthy[] = $found;
            }
        }

        return $unhealthy;
    }

    /** @return list<AccountHealthData> */
    private function socialreinsAccounts(SocialreinsConfig $config): array
    {
        $unhealthy = [];

        foreach ($config->configuredLanguages() as $language) {
            foreach ((new SocialreinsClient($config, $language))->connections() as $row) {
                if (($found = AccountHealthData::fromSocialreins($row, $language)) !== null) {
                    $unhealthy[] = $found;
                }
            }
        }

        return $unhealthy;
    }

    /** @param  list<AccountHealthData>  $unhealthy */
    private function reconcile(Workspace $workspace, string $source, array $unhealthy, CarbonImmutable $now): int
    {
        $sent = 0;
        $seen = [];

        foreach ($unhealthy as $account) {
            $key = "{$source}:{$account->accountId}";
            $seen[] = $key;
            $alert = AccountAlert::query()->firstOrNew(['workspace_id' => $workspace->id, 'account_key' => $key]);

            // A resolved row coming back is a new incident: it alerts again.
            if (! $alert->exists || $alert->resolved_at !== null) {
                $alert->fill(['first_seen_at' => $now, 'notified_at' => null, 'notified_severity' => null]);
            }

            $alert->fill([
                'source' => $source,
                'platform' => $account->platform,
                'handle' => $account->handle,
                'provider_workspace' => $account->providerWorkspace,
                'severity' => $account->severity,
                'reason' => $account->reason,
                'reconnect_url' => $account->reconnectUrl,
                'last_seen_at' => $now,
                'resolved_at' => null,
            ])->save();

            $worse = $alert->notified_severity === AccountAlert::EXPIRING && $alert->severity === AccountAlert::RECONNECT;

            if (($alert->notified_at === null || $worse) && $this->notify->handle($alert) > 0) {
                $alert->forceFill(['notified_at' => $now, 'notified_severity' => $alert->severity])->save();
                $sent++;
            }
        }

        AccountAlert::query()
            ->where('workspace_id', $workspace->id)
            ->where('source', $source)
            ->open()
            ->whereNotIn('account_key', $seen)
            ->update(['resolved_at' => $now]);

        return $sent;
    }
}
