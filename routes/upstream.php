<?php

use App\Http\Controllers\FakeUpstreamController;
use Illuminate\Support\Facades\Route;

// Loaded only when FAKE_UPSTREAM=true (see bootstrap/app.php). No middleware groups: no session, no CSRF.

Route::get('/api/{account}/profiles/{username}', [FakeUpstreamController::class, 'profile']);

Route::post('/_fake/run', [FakeUpstreamController::class, 'start']);
Route::delete('/_fake/run', [FakeUpstreamController::class, 'reset']);
Route::get('/_fake/state', [FakeUpstreamController::class, 'state']);
