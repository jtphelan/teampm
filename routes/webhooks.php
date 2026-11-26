<?php

use App\Http\Controllers\Webhooks\PostmarkInboundController;
use App\Http\Middleware\VerifyPostmarkWebhook;
use Illuminate\Support\Facades\Route;

/*
 * Stateless webhook routes, registered outside the web middleware group in bootstrap/app.php.
 */
Route::post('webhooks/postmark/inbound', PostmarkInboundController::class)
    ->middleware(VerifyPostmarkWebhook::class)
    ->name('webhooks.postmark.inbound');
