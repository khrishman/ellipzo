<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('campaigns:process')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('deposits:check-online')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('deposits:collect-returns')->hourly()->withoutOverlapping();
Schedule::command('payouts:check-provider')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('offerwalls:mature')->everyFifteenMinutes()->withoutOverlapping();
Schedule::command('risk:prune-signals')->dailyAt('03:10')->withoutOverlapping();
