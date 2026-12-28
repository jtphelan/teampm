<?php

use App\Http\Controllers\UserAvatarController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', 'settings/profile');

    Route::livewire('settings/profile', 'pages::settings.profile')->name('profile.edit');

    /*
     * Profile photos. Outside "verified" because the profile page, which shows the user's own photo, is too. The
     * controller checks the link's signature and that the viewer may see the person.
     */
    Route::get('users/{user}/avatar', [UserAvatarController::class, 'show'])->name('users.avatar');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::livewire('settings/appearance', 'pages::settings.appearance')->name('appearance.edit');

    Route::livewire('settings/connected-apps', 'pages::settings.connected-apps')->name('connected-apps.edit');

    Route::livewire('settings/security', 'pages::settings.security')
        ->middleware([
            'password.confirm',
        ])
        ->name('security.edit');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
