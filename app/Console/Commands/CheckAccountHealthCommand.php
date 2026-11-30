<?php

namespace App\Console\Commands;

use App\Actions\Accounts\CheckAccountHealthAction;
use Illuminate\Console\Command;

class CheckAccountHealthCommand extends Command
{
    protected $signature = 'accounts:check-health';

    protected $description = 'Alert when a PostSyncer or SocialReins account needs reconnecting (read-only)';

    public function handle(CheckAccountHealthAction $action): int
    {
        $this->info("Sent {$action->handle()} account alert(s).");

        return self::SUCCESS;
    }
}
