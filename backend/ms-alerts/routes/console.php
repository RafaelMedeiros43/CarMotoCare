<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Tarefa diária (docs/mqtt/mqtt-contract.md, secção 6), corrida pelo schedule:work do serviço ms-alerts-scheduler.
Schedule::command('alerts:daily')
    ->dailyAt((string) config('alerts.daily_at'))
    ->timezone((string) config('alerts.timezone'))
    // Sem isto, o Laravel deita a saída para /dev/null e os logs não aparecem no "docker compose logs".
    ->appendOutputTo('/proc/1/fd/1');
