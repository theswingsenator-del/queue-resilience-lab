<?php

namespace App\Console\Commands;

use App\Models\Account;
use Illuminate\Console\Command;

/**
 * Un-pause an account that was paused on a 401 (bad credentials for the whole account). Pausing is
 * automatic; resuming is deliberate, so it is a manual command to run once the token is fixed.
 */
class ResumeAccount extends Command
{
    protected $signature = 'accounts:resume {slug}';

    protected $description = 'Clear paused_at on an account so its profiles are scheduled again.';

    public function handle(): int
    {
        $slug = (string) $this->argument('slug');
        $account = Account::where('slug', $slug)->first();
        if (! $account) {
            $this->error("No account with slug '{$slug}'.");

            return self::FAILURE;
        }

        if ($account->paused_at === null) {
            $this->info("Account '{$slug}' is already active.");

            return self::SUCCESS;
        }

        $account->forceFill(['paused_at' => null])->save();
        $this->info("Resumed account '{$slug}'. Its due profiles will be scheduled again.");

        return self::SUCCESS;
    }
}
