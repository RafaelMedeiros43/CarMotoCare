<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Regras dos alertas (docs/mqtt/mqtt-contract.md, secções 4 e 6)
|--------------------------------------------------------------------------
*/

return [

    // Um alerta por km cria-se quando nextAlertKm - km <= km_threshold (secção 4 e bloco 3 da tarefa diária).
    'km_threshold' => (int) env('ALERT_KM_THRESHOLD', 1000),

    // A tarefa diária alerta os prazos e as peças com data até daqui a days_ahead dias (secção 6).
    'days_ahead' => (int) env('ALERT_DAYS_AHEAD', 30),

    // Hora e fuso da tarefa diária (schedule:work, routes/console.php).
    'daily_at' => env('ALERTS_DAILY_AT', '08:00'),
    'timezone' => env('ALERTS_TIMEZONE', 'Atlantic/Azores'),

];
