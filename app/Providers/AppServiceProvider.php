<?php

namespace App\Providers;

use App\Refresh\AccountCooldown;
use App\Refresh\AccountFunnel;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Build the per-account cooldown and funnel from config so env overrides apply, rather than
        // letting the container resolve them with their constructor defaults.
        $this->app->singleton(AccountCooldown::class, fn () => AccountCooldown::fromConfig());
        $this->app->singleton(AccountFunnel::class, fn () => AccountFunnel::fromConfig());
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
