<?php

use Illuminate\Support\Facades\Route;

/*
 * Registered inside the auth + verified group in routes/web.php. Each page authorizes its admin ability in mount(),
 * so the pages do not exist (404) for clients and subcontractors.
 */
Route::prefix('admin')->name('admin.')->group(function () {
    Route::livewire('companies', 'pages::admin.companies')->name('companies.index');
    Route::livewire('people', 'pages::admin.people')->name('people.index');
    Route::livewire('tags', 'pages::admin.tags')->name('tags.index');
});
