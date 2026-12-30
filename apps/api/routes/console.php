<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('horizon:snapshot')->everyFiveMinutes();
Schedule::command('myinvois:resume-lost-jobs')->everyFiveMinutes();
Schedule::command('invoices:send-missed-notifications')->everyFiveMinutes();

// Every hour, because a computer that is off at night would miss a daily run.
Schedule::command('myinvois:delete-old-logs')->hourly();
