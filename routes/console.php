<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Requires the system cron entry: * * * * * php artisan schedule:run
Schedule::command('bomtrato:retry-webhooks')->everyFiveMinutes()->withoutOverlapping();
