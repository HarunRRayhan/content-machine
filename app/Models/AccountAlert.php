<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A PostSyncer or SocialReins account that needs attention, open until `resolved_at`.
 * Raised and closed by CheckAccountHealthAction.
 *
 * @property int $id
 * @property int $workspace_id
 * @property string $account_key
 * @property string $source
 * @property string $platform
 * @property string $handle
 * @property string $provider_workspace
 * @property string $severity
 * @property string|null $reason
 * @property string $reconnect_url
 * @property CarbonImmutable $first_seen_at
 * @property CarbonImmutable $last_seen_at
 * @property CarbonImmutable|null $notified_at
 * @property string|null $notified_severity
 * @property CarbonImmutable|null $resolved_at
 */
class AccountAlert extends Model
{
    public const SOURCE_POSTSYNCER = 'postsyncer';

    public const SOURCE_SOCIALREINS = 'socialreins';

    /** Posts to this account fail until it is connected again. */
    public const RECONNECT = 'reconnect';

    /** The sign-in ends within days and nothing renews it. */
    public const EXPIRING = 'expiring';

    /** @var list<string> */
    protected $fillable = [
        'workspace_id', 'account_key', 'source', 'platform', 'handle', 'provider_workspace',
        'severity', 'reason', 'reconnect_url', 'first_seen_at', 'last_seen_at',
        'notified_at', 'notified_severity', 'resolved_at',
    ];

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'notified_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Workspace, $this> */
    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    /**
     * @param  Builder<AccountAlert>  $query
     * @return Builder<AccountAlert>
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('resolved_at');
    }

    /** The one-line text for the dashboard banner and the Telegram message. */
    public function message(): string
    {
        $label = ucfirst($this->platform).' '.$this->handle;
        $where = "{$this->provider_workspace} ({$this->sourceName()})";
        $what = $this->severity === self::RECONNECT
            ? 'needs reconnecting, posts to it will fail'
            : 'sign-in ends soon, reconnect it before then';

        return "{$label} in {$where} {$what}".($this->reason ? ": {$this->reason}" : '').". Reconnect: {$this->reconnect_url}";
    }

    private function sourceName(): string
    {
        return $this->source === self::SOURCE_POSTSYNCER ? 'PostSyncer' : 'SocialReins';
    }
}
