<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

use Illuminate\Support\Facades\Schedule;

// Claim and dispatch due profiles once a minute (the claim prevents double queueing).
// withoutOverlapping(5): a 5-minute lock, so a scheduler killed mid-run frees it in minutes, not
// after the 24h default.
Schedule::command('profiles:schedule-due')->everyMinute()->withoutOverlapping(5);
