<?php

use App\Http\Controllers\Api\SubmissionController;
use App\Http\Middleware\AuthenticateSubmissionApiKey;
use Illuminate\Support\Facades\Route;

/*
 * Stateless API routes under /api/v1, registered outside the web middleware group in bootstrap/app.php. Every
 * response carries X-Robots-Tag: noindex.
 */
Route::post('submissions', SubmissionController::class)
    ->middleware(['throttle:120,1', AuthenticateSubmissionApiKey::class, 'throttle:submissions-api'])
    ->name('api.submissions.store');
