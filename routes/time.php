<?php

use App\Http\Controllers\MyTimeExportController;
use App\Http\Controllers\TimeReportExportController;
use Illuminate\Support\Facades\Route;

/*
 * Registered inside the auth + verified group in routes/web.php. Time does not exist for clients (404), and reports
 * do not exist for anyone but admins (404); each page and export authorizes itself. The time
 * export holds only the signed-in user's own entries.
 */
Route::livewire('time', 'pages::time.index')->name('time.index');
Route::get('time/export', MyTimeExportController::class)->name('time.export');
Route::livewire('reports/time', 'pages::reports.time')->name('reports.time');
Route::get('reports/time/export', TimeReportExportController::class)->name('reports.time.export');
