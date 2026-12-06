<?php

return [

    /*
    |--------------------------------------------------------------------------
    | RabbitMQ (rabbitmq_mqtt plugin, internal port 1883)
    |--------------------------------------------------------------------------
    |
    | Used only by the alerts:listen command, which forwards app/alert/created to the browser
    | (docs/mqtt/mqtt-contract.md, section 5). The REST API never talks to the broker.
    |
    */

    'host' => env('MQTT_HOST', 'rabbitmq'),
    'port' => (int) env('MQTT_PORT', 1883),

    // Must start with the broker username "eapi" (docs/mqtt/mqtt-contract.md, section 1).
    'client_id' => env('MQTT_CLIENT_ID', 'eapi-alerts-listener'),
    'username' => env('MQTT_USERNAME'),
    'password' => env('MQTT_PASSWORD'),

    'topics' => [
        'alert_created' => 'app/alert/created',
    ],

];
