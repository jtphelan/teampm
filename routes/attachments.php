<?php

use App\Http\Controllers\AttachmentController;
use Illuminate\Support\Facades\Route;

/*
 * Registered inside the auth + verified group in routes/web.php. Downloads always go through this route, which
 * authorizes the file before handing out a short-lived storage URL.
 */
Route::get('attachments/{attachment}', [AttachmentController::class, 'show'])->name('attachments.show');
