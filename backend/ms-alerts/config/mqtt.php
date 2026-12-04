<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | RabbitMQ (plugin rabbitmq_mqtt, porta interna 1883)
    |--------------------------------------------------------------------------
    */

    'host' => env('MQTT_HOST', 'rabbitmq'),
    'port' => (int) env('MQTT_PORT', 1883),

    // Identificador do subscritor (sessão persistente: tem de ser estável entre reinícios).
    // A ligação que publica usa "{client_id}-publisher", porque o broker não aceita dois clientes com o mesmo id.
    // Tem de começar pelo username do broker (docs/mqtt/mqtt-contract.md, secção 1).
    'client_id' => env('MQTT_CLIENT_ID', 'ms-alerts'),
    'username' => env('MQTT_USERNAME'),
    'password' => env('MQTT_PASSWORD'),

    // Espera entre tentativas de ligação quando o broker cai ou ainda não está pronto.
    'reconnect_delay_seconds' => (int) env('MQTT_RECONNECT_DELAY_SECONDS', 5),

    'topics' => [
        'vehicle_state' => 'app/vehicle/state',
        'alert_created' => 'app/alert/created',
    ],

    /*
    |--------------------------------------------------------------------------
    | Limites dos alertas
    |--------------------------------------------------------------------------
    | Um alerta por km cria-se quando nextAlertKm - km <= km_threshold (docs/mqtt/mqtt-contract.md, secção 4).
    | A tarefa diária alerta os prazos e as peças com data até daqui a days_ahead dias (secção 6).
    */

    'km_threshold' => (int) env('ALERT_KM_THRESHOLD', 1000),

    'days_ahead' => (int) env('ALERT_DAYS_AHEAD', 30),

];
