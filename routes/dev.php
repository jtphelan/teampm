<?php

use App\Http\Controllers\Dev\DevLoginController;
use Illuminate\Support\Facades\Route;

/*
 * Local-only helpers, required from routes/web.php only when DevLoginController::isEnabled() (the local environment
 * with DEV_LOGIN_ENABLED=true).
 */
Route::get('dev/login/{role}', DevLoginController::class)
    ->whereIn('role', ['admin', 'client', 'sub'])
    ->name('dev.login');
