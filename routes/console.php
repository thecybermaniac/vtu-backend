<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Settle purchases whose vendor outcome was unknown (timeouts etc.). Needs a
// scheduler running: `* * * * * php artisan schedule:run`.
Schedule::command('purchases:reconcile')->everyMinute()->withoutOverlapping();
