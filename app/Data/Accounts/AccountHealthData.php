<?php

namespace App\Data\Accounts;

use App\Models\AccountAlert;
use Carbon\CarbonImmutable;

/**
 * One account that is not healthy, as read from PostSyncer or SocialReins.
 */
final readonly class AccountHealthData
{
    /** How far ahead of a sign-in that cannot renew itself the account is flagged. */
    public const WARN_DAYS = 7;

    /** The alert columns are VARCHAR(255): a provider value never decides whether a row saves. */
    private const COLUMN_LIMIT = 255;

    /** Room for the "source:" prefix inside the 255-character account_key. */
    private const ID_LIMIT = 200;

    public const POSTSYNCER_URL = 'https://app.postsyncer.com/accounts';

    public const SOCIALREINS_URL = 'https://socialreins.com (open the team, then Connections)';

    public function __construct(
        public string $source,
        public string $accountId,
        public string $platform,
        public string $handle,
        public string $providerWorkspace,
        public string $severity,
        public ?string $reason,
        public string $reconnectUrl,
    ) {}

    /**
     * One row of PostSyncer's GET /accounts. Null when the account is fine.
     *
     * @param  array<string, mixed>  $row
     */
    public static function fromPostsyncer(array $row, string $providerWorkspace, ?CarbonImmutable $now = null): ?self
    {
        $endsAt = is_string($row['sign_in_ends_at'] ?? null) ? CarbonImmutable::parse($row['sign_in_ends_at']) : null;
        $soon = $endsAt !== null && $endsAt->lessThanOrEqualTo(($now ?? CarbonImmutable::now())->addDays(self::WARN_DAYS));
        $dead = ($row['needs_reconnect'] ?? false) === true || ($row['has_expired'] ?? false) === true;

        if (! $dead && ! $soon) {
            return null;
        }

        $reason = $dead
            ? (is_string($row['reconnect_reason'] ?? null) && $row['reconnect_reason'] !== '' ? $row['reconnect_reason'] : null)
            : 'sign-in ends '.$endsAt->toDateString();

        return new self(
            source: AccountAlert::SOURCE_POSTSYNCER,
            accountId: self::clip((string) ($row['id'] ?? ''), self::ID_LIMIT),
            platform: self::clip(strtolower((string) ($row['platform'] ?? 'unknown'))),
            handle: self::handle($row),
            providerWorkspace: self::clip($providerWorkspace),
            severity: $dead ? AccountAlert::RECONNECT : AccountAlert::EXPIRING,
            reason: $reason,
            reconnectUrl: self::POSTSYNCER_URL,
        );
    }

    /**
     * One row of SocialReins' GET /v1/connections (`status` is ok, expiring or reconnect).
     * Null when the account is fine.
     *
     * @param  array<string, mixed>  $row
     */
    public static function fromSocialreins(array $row, string $language): ?self
    {
        $status = $row['status'] ?? 'ok';

        if (! in_array($status, [AccountAlert::RECONNECT, AccountAlert::EXPIRING], true)) {
            return null;
        }

        return new self(
            source: AccountAlert::SOURCE_SOCIALREINS,
            accountId: self::clip((string) ($row['id'] ?? ''), self::ID_LIMIT),
            platform: self::clip(strtolower((string) ($row['provider'] ?? 'unknown'))),
            handle: self::handle($row),
            providerWorkspace: self::clip(ucfirst($language)),
            severity: $status,
            reason: $status === AccountAlert::EXPIRING && is_string($row['token_expires_at'] ?? null)
                ? 'token ends '.CarbonImmutable::parse($row['token_expires_at'])->toDateString()
                : null,
            reconnectUrl: self::SOCIALREINS_URL,
        );
    }

    /** @param array<string, mixed> $row */
    private static function handle(array $row): string
    {
        foreach (['username', 'handle', 'name', 'display_name'] as $key) {
            if (is_string($row[$key] ?? null) && trim($row[$key]) !== '') {
                return self::clip('@'.ltrim(trim($row[$key]), '@'));
            }
        }

        return self::clip('account '.(is_scalar($row['id'] ?? null) ? $row['id'] : '?'));
    }

    private static function clip(string $value, int $limit = self::COLUMN_LIMIT): string
    {
        return mb_substr($value, 0, $limit);
    }
}
