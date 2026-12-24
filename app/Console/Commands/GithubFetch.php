<?php

namespace App\Console\Commands;

use App\Models\Account;
use Illuminate\Console\Command;

/** Refresh a real GitHub profile through Horizon and print what was stored. */
class GithubFetch extends Command
{
    protected $signature = 'github:fetch {username}';

    protected $description = 'Fetch a real GitHub profile through the queue (followers are stored as likes).';

    public function handle(): int
    {
        // The token column is required; GitHub requests use GITHUB_TOKEN (optional) instead.
        Account::firstOrCreate(['slug' => 'github'], ['name' => 'GitHub', 'api_token' => 'unused']);

        return $this->call('profiles:fetch', ['account' => 'github', 'username' => $this->argument('username')]);
    }
}
