<?php

use App\Http\Controllers\CurrentUserController;
use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

Route::get('/health', HealthController::class);

Route::middleware('auth')->group(function () {
    Route::get('/auth/me', CurrentUserController::class);
});
