<?php

use Illuminate\Support\Facades\Route;

/*
 * Registered inside the auth + verified group in routes/web.php.
 *
 * The three projects.show routes share one page component, which authorizes the project, list and task in mount().
 * Do not add `can:` middleware to the task route: Livewire re-runs route middleware on every update request against
 * the original route parameters, so it would keep re-checking the task the page was first opened with.
 */
Route::scopeBindings()->group(function () {
    Route::livewire('projects', 'pages::projects.index')->name('projects.index');
    Route::livewire('projects/{project}', 'pages::projects.show')->name('projects.show');
    Route::livewire('projects/{project}/lists/{taskList}', 'pages::projects.show')->name('projects.task-lists.show');
    Route::livewire('projects/{project}/tasks/{task}', 'pages::projects.show')->name('projects.tasks.show');
    Route::livewire('projects/{project}/settings', 'pages::projects.settings')->name('projects.settings');
    Route::livewire('projects/{project}/files', 'pages::projects.files')->name('projects.files');
    Route::livewire('projects/{project}/notebooks', 'pages::projects.notebooks.index')->name('projects.notebooks.index');
    Route::livewire('projects/{project}/notebooks/{notebook}', 'pages::projects.notebooks.show')->name('projects.notebooks.show');
    Route::livewire('projects/{project}/activity', 'pages::projects.activity')->name('projects.activity');
});

Route::livewire('my-work', 'pages::my-work')->name('my-work');
