<?php

namespace App\Console\Commands;

use App\Models\Profile;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profiles:search {q : Text to look for in username or display name}')]
#[Description('Search profiles by username or display name (Laravel Scout, database driver)')]
class SearchProfiles extends Command
{
    public function handle(): int
    {
        $profiles = Profile::search($this->argument('q'))->get()->load('account');

        if ($profiles->isEmpty()) {
            $this->info('No profiles found.');

            return self::SUCCESS;
        }

        $this->table(
            ['id', 'account', 'username', 'display name', 'likes'],
            $profiles->map(fn (Profile $p) => [
                $p->id,
                $p->account->slug,
                $p->username,
                $p->display_name,
                $p->likes ?? 'n/a',   // NULL = never had a valid value; shown differently from 0
            ]),
        );

        return self::SUCCESS;
    }
}
