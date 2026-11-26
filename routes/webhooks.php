<?php

use App\Http\Controllers\Webhooks\PostmarkInboundController;
use Illuminate\Support\Facades\Route;

/*
 * Stateless webhook routes, registered outside the web middleware group in bootstrap/app.php.
 */
Route::post('webhooks/postmark/inbound', PostmarkInboundController::class)->name('webhooks.postmark.inbound');
