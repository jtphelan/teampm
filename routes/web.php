<?php

use App\Http\Controllers\Dev\DevLoginController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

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

require __DIR__.'/settings.php';

if (DevLoginController::isEnabled()) {
    require __DIR__.'/dev.php';
}
