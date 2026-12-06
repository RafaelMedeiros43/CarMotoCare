<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Clients\MqttConnectionFactory;
use App\Services\ObdTelemetryService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use PhpMqtt\Client\MqttClient;
use Throwable;

/**
 * Daemon que subscreve obd/telemetry/+ no RabbitMQ (sessão persistente, QoS 1) e entrega cada
 * leitura ao ObdTelemetryService. Nenhuma mensagem nem falha de HTTP termina o processo.
 *
 * Se a ligação ao broker cair, o comando termina com erro e o Docker volta a arrancá-lo (restart: unless-stopped);
 * o broker guarda as mensagens que chegarem entretanto.
 */
final class ConsumeObdTelemetry extends Command
{
    protected $signature = 'obd:consume';

    protected $description = 'Subscreve obd/telemetry/+ e processa as leituras do dispositivo OBD';

    public function handle(ObdTelemetryService $service): int
    {
        $filter = (string) config('mqtt.topics.telemetry_filter', 'obd/telemetry/+');
        $client = MqttConnectionFactory::client((string) config('mqtt.client_id'));

        $this->stopOnSignal($client);

        // O handler tem de estar registado ANTES de ligar e de subscrever. Passado ao subscribe(), a
        // php-mqtt só o associa depois do SUBACK, mas o broker entrega logo as mensagens que guardou
        // com o serviço parado; a biblioteca confirma-as (PUBACK) e deita-as fora sem as tratar.
        $client->registerMessageReceivedEventHandler(
            function (MqttClient $client, string $topic, string $message) use ($service): void {
                try {
                    $service->handle($topic, $message);
                } catch (Throwable $e) {
                    Log::error(
                        sprintf('Erro inesperado ao tratar uma mensagem MQTT: %s', $e->getMessage()),
                        ['topic' => $topic, 'exception' => $e::class],
                    );
                }
            },
        );

        // cleanSession = false: o broker guarda as mensagens enquanto o serviço estiver em baixo.
        $client->connect(MqttConnectionFactory::settings(), false);
        $client->subscribe($filter, null, MqttClient::QOS_AT_LEAST_ONCE);

        $this->logInfo(sprintf('Ligado ao broker %s:%d; subscrito a %s.', config('mqtt.host'), config('mqtt.port'), $filter));

        // Corre até SIGINT/SIGTERM. Se a ligação cair, lança uma exceção: o Laravel regista-a e o processo termina.
        $client->loop(true);
        $client->disconnect();

        $this->logInfo('Consumidor OBD terminado.');

        return self::SUCCESS;
    }

    /**
     * SIGTERM (docker compose stop) e SIGINT (Ctrl+C) param o loop() para desligar de forma limpa. O php é o
     * processo 1 do contentor: sem handler, o Linux não lhe entrega o SIGTERM e o Docker só o pára ao fim de 10 s.
     */
    private function stopOnSignal(MqttClient $client): void
    {
        if (! function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);
        pcntl_signal(SIGINT, fn () => $client->interrupt());
        pcntl_signal(SIGTERM, fn () => $client->interrupt());
    }

    private function logInfo(string $message): void
    {
        $this->info($message);
        Log::info($message);
    }
}
