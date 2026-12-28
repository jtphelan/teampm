<?php

use App\Http\Controllers\Dev\DevLoginController;
use App\Http\Middleware\NoIndex;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::get('/', fn (Request $request) => to_route($request->user() ? 'dashboard' : 'login'))->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('dashboard', 'pages::dashboard')->name('dashboard');

    require __DIR__.'/projects.php';
    require __DIR__.'/admin.php';
    require __DIR__.'/time.php';
    require __DIR__.'/attachments.php';
});

Route::livewire('invitations/{token}', 'pages::invitations.accept')
    ->middleware(['guest', 'throttle:30,1'])
    ->name('invitations.accept');

/*
 * Public task submission pages: open to guests and signed-in users alike, never indexed and never linked from any
 * public page. The form looks its project up itself, so an unknown slug and a disabled form give the same 404.
 */
Route::middleware([NoIndex::class, 'throttle:60,1'])->group(function () {
    Route::livewire('submit/confirm/{token}', 'pages::submissions.confirm')->name('submissions.confirm');
    Route::livewire('submit/{slug}', 'pages::submissions.create')->name('submissions.create');
});

require __DIR__.'/settings.php';

if (DevLoginController::isEnabled()) {
    require __DIR__.'/dev.php';
}
