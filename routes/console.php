<?php

use App\Models\InboundEmail;
use App\Models\TaskSubmission;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('model:prune', ['--model' => [InboundEmail::class, TaskSubmission::class]])
    ->daily()
    ->onOneServer()
    ->withoutOverlapping();

Schedule::command('time:stop-stale-timers')
    ->hourly()
    ->onOneServer()
    ->withoutOverlapping();
