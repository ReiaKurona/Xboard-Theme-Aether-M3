<?php

use Illuminate\Support\Facades\Route;
use Plugin\AdaptiveUserRate\Controllers\RateStatusController;

Route::get('/api/v1/adaptive-user-rate/status', RateStatusController::class)
    ->middleware(['user', 'throttle:30,1']);
