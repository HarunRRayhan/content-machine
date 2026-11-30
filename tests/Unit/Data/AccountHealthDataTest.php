<?php

namespace Tests\Unit\Data;

use App\Data\Accounts\AccountHealthData;
use App\Models\AccountAlert;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;

class AccountHealthDataTest extends TestCase
{
    public function test_postsyncer_flags_needs_reconnect_and_expired_but_not_a_healthy_account(): void
    {
        $now = CarbonImmutable::parse('2026-11-30');

        $this->assertNull(AccountHealthData::fromPostsyncer(['id' => 1, 'platform' => 'x', 'needs_reconnect' => false, 'has_expired' => false], 'W', $now));
        $this->assertSame(AccountAlert::RECONNECT, AccountHealthData::fromPostsyncer(['id' => 1, 'platform' => 'x', 'needs_reconnect' => true], 'W', $now)?->severity);
        $this->assertSame(AccountAlert::RECONNECT, AccountHealthData::fromPostsyncer(['id' => 1, 'platform' => 'x', 'has_expired' => true], 'W', $now)?->severity);
    }

    public function test_postsyncer_warns_only_within_a_week_of_the_sign_in_ending(): void
    {
        $now = CarbonImmutable::parse('2026-11-30');
        $row = fn (string $ends): array => ['id' => 1, 'platform' => 'x', 'sign_in_ends_at' => $ends];

        $this->assertSame(AccountAlert::EXPIRING, AccountHealthData::fromPostsyncer($row('2026-12-05T00:00:00+00:00'), 'W', $now)?->severity);
        $this->assertNull(AccountHealthData::fromPostsyncer($row('2031-01-20T10:15:00+00:00'), 'W', $now));
    }

    public function test_socialreins_status_maps_and_ok_is_ignored(): void
    {
        $this->assertNull(AccountHealthData::fromSocialreins(['id' => 'a', 'provider' => 'x', 'status' => 'ok'], 'english'));
        $this->assertSame(AccountAlert::EXPIRING, AccountHealthData::fromSocialreins(['id' => 'a', 'provider' => 'x', 'status' => 'expiring', 'handle' => 'h'], 'english')?->severity);
        $this->assertSame('English', AccountHealthData::fromSocialreins(['id' => 'a', 'provider' => 'x', 'status' => 'reconnect'], 'english')?->providerWorkspace);
    }
}
