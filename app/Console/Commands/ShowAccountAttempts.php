<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\RefreshAttempt;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('profiles:attempts {account : Account id or slug} {--limit=20 : Rows to show} {--failed : Only non-success outcomes}')]
#[Description('Support view: the latest refresh attempts for one account, newest first.')]
class ShowAccountAttempts extends Command
{
    public function handle(): int
    {
        $key = (string) $this->argument('account');
        $account = is_numeric($key)
            ? Account::find((int) $key)
            : Account::where('slug', $key)->first();

        if (! $account) {
            $this->error("No account matching '{$key}'.");

            return self::FAILURE;
        }

        $query = RefreshAttempt::query()
            ->where('account_id', $account->id)
            ->when($this->option('failed'), fn ($q) => $q->where('outcome', '!=', 'success'))
            ->orderByDesc('started_at')
            ->limit((int) $this->option('limit'));

        $rows = $query->get()->map(fn (RefreshAttempt $a) => [
            $a->started_at?->format('Y-m-d H:i:s.v'),
            $a->profile_id,
            $a->outcome,
            $a->http_status ?? '-',
            $a->applied ? 'yes' : 'no',
            $a->wait_ms,
            $a->duration_ms,
            $a->revision_received ?? '-',
            \Illuminate\Support\Str::limit((string) $a->error_detail, 40, ''),
        ]);

        $this->info("Account #{$account->id} ({$account->slug}), latest attempts:");
        $this->table(
            ['started_at', 'profile', 'outcome', 'http', 'applied', 'wait_ms', 'dur_ms', 'rev', 'detail'],
            $rows,
        );

        return self::SUCCESS;
    }
}
