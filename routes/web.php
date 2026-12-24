<?php

use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    // This service is a queue worker; the root path is a simple liveness check.
    return response()->json(['service' => 'queue-resilience-lab', 'status' => 'ok']);
});
