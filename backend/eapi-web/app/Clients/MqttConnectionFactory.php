<?php

namespace App\Clients;

use PhpMqtt\Client\ConnectionSettings;
use PhpMqtt\Client\MqttClient;

/**
 * Builds the MQTT client and its connection settings from config/mqtt.php.
 * Same code as in the ms-alerts; here it is used only by the alerts:listen command (subscriber).
 */
final class MqttConnectionFactory
{
    public static function client(string $clientId): MqttClient
    {
        return new MqttClient(
            (string) config('mqtt.host'),
            (int) config('mqtt.port'),
            $clientId,
            MqttClient::MQTT_3_1_1,
        );
    }

    public static function settings(): ConnectionSettings
    {
        $username = config('mqtt.username');
        $password = config('mqtt.password');

        return (new ConnectionSettings)
            // Empty credentials become null, so the broker refuses the connection (no anonymous access).
            ->setUsername(is_string($username) && $username !== '' ? $username : null)
            ->setPassword(is_string($password) && $password !== '' ? $password : null)
            ->setKeepAliveInterval(30)
            ->setConnectTimeout(10)
            ->setSocketTimeout(5)
            // No reconnection here: if the connection is lost the command ends and Docker starts it again.
            ->setReconnectAutomatically(false);
    }
}
