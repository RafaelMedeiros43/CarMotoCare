<?php

namespace App\Console\Commands;

use App\Clients\MqttConnectionFactory;
use App\Services\AlertForwardService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use PhpMqtt\Client\MqttClient;
use Throwable;

/**
 * Daemon that subscribes to app/alert/created on RabbitMQ (temporary session, QoS 1) and hands each message
 * to the AlertForwardService, which sends it to the browser through Reverb (docs/mqtt/mqtt-contract.md,
 * section 5). Runs as the eapi-alerts-listener service; only one may run (section 2). No message and no
 * Reverb failure ends the process. Same loop as the alerts:consume command of the ms-alerts.
 */
final class ListenAlertCreated extends Command
{
    protected $signature = 'alerts:listen';

    protected $description = 'Subscreve app/alert/created e envia cada alerta ao browser (Reverb)';

    private bool $stopping = false;

    private ?MqttClient $client = null;

    public function handle(AlertForwardService $service): int
    {
        $this->registerSignalHandlers();

        $delay = max(1, (int) config('mqtt.reconnect_delay_seconds', 5));
        $filter = (string) config('mqtt.topics.alert_created', 'app/alert/created');

        while (! $this->stopping) {
            $this->client = MqttConnectionFactory::client((string) config('mqtt.client_id'));

            try {
                // Registered before connecting, as in the ms-alerts: a handler passed to subscribe() is only
                // attached after the SUBACK, so a message delivered right away would be acknowledged and lost.
                $this->client->registerMessageReceivedEventHandler(
                    function (MqttClient $client, string $topic, string $message) use ($service): void {
                        try {
                            $service->handle($message);
                        } catch (Throwable $e) {
                            // E.g. Reverb down: the alert stays visible in GET /alerts (no retry).
                            Log::error(
                                sprintf('Erro ao enviar um alerta ao browser: %s', $e->getMessage()),
                                ['topic' => $topic, 'exception' => $e::class],
                            );
                        }
                    },
                );

                // cleanSession = true (temporary session): alerts published while the EAPI is down are not
                // kept by the broker; the browser gets them from GET /alerts.
                $this->client->connect(MqttConnectionFactory::settings(), true);

                $this->client->subscribe($filter, null, MqttClient::QOS_AT_LEAST_ONCE);

                $this->logInfo(sprintf('Ligado ao broker %s:%d; subscrito a %s.', config('mqtt.host'), config('mqtt.port'), $filter));

                $this->client->loop(true);
            } catch (Throwable $e) {
                Log::error(
                    sprintf('Ligação MQTT perdida ou indisponível: %s', $e->getMessage()),
                    ['exception' => $e::class],
                );
            } finally {
                $this->disconnectQuietly();
            }

            if ($this->stopping) {
                break;
            }

            $this->logInfo(sprintf('A tentar nova ligação ao broker dentro de %d s.', $delay));
            $this->waitBeforeReconnect($delay);
        }

        $this->logInfo('Ouvinte de alertas terminado.');

        return self::SUCCESS;
    }

    /**
     * SIGTERM (docker compose stop) and SIGINT (Ctrl+C) end the loop and disconnect cleanly.
     */
    private function registerSignalHandlers(): void
    {
        if (! function_exists('pcntl_async_signals') || ! function_exists('pcntl_signal')) {
            return;
        }

        pcntl_async_signals(true);

        $stop = function (): void {
            $this->stopping = true;
            $this->client?->interrupt();
        };

        pcntl_signal(SIGINT, $stop);
        pcntl_signal(SIGTERM, $stop);
    }

    private function waitBeforeReconnect(int $seconds): void
    {
        $ticks = $seconds * 10;

        for ($i = 0; $i < $ticks && ! $this->stopping; $i++) {
            usleep(100000);
        }
    }

    private function disconnectQuietly(): void
    {
        $client = $this->client;
        $this->client = null;

        if ($client === null) {
            return;
        }

        try {
            if ($client->isConnected()) {
                $client->disconnect();
            }
        } catch (Throwable) {
            // The connection was already gone; nothing to do.
        }
    }

    private function logInfo(string $message): void
    {
        $this->info($message);
        Log::info($message);
    }
}
