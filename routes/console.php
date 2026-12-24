<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Alertes d'échéance des licences, une fois par jour (le planificateur doit être actif)
Schedule::command('merimap:license-alerts')
    ->dailyAt(config('merimap.licenses.alert_time'))
    ->timezone(config('merimap.timezone'))
    ->withoutOverlapping();
