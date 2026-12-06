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
 * Reverb failure ends the process. Same code as the alerts:consume command of the ms-alerts.
 *
 * If the connection to the broker is lost, the command ends with an error and Docker starts it again
 * (restart: unless-stopped).
 */
final class ListenAlertCreated extends Command
{
    protected $signature = 'alerts:listen';

    protected $description = 'Subscreve app/alert/created e envia cada alerta ao browser (Reverb)';

    public function handle(AlertForwardService $service): int
    {
        $filter = (string) config('mqtt.topics.alert_created', 'app/alert/created');
        $client = MqttConnectionFactory::client((string) config('mqtt.client_id'));

        $this->stopOnSignal($client);

        // Registered before connecting, as in the ms-alerts: a handler passed to subscribe() is only
        // attached after the SUBACK, so a message delivered right away would be acknowledged and lost.
        $client->registerMessageReceivedEventHandler(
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
        $client->connect(MqttConnectionFactory::settings(), true);
        $client->subscribe($filter, null, MqttClient::QOS_AT_LEAST_ONCE);

        $this->logInfo(sprintf('Ligado ao broker %s:%d; subscrito a %s.', config('mqtt.host'), config('mqtt.port'), $filter));

        // Runs until SIGINT/SIGTERM. If the connection is lost it throws: Laravel logs it and the process ends.
        $client->loop(true);
        $client->disconnect();

        $this->logInfo('Ouvinte de alertas terminado.');

        return self::SUCCESS;
    }

    /**
     * SIGTERM (docker compose stop) and SIGINT (Ctrl+C) stop the loop() so it disconnects cleanly. php is process 1
     * of the container: without a handler Linux does not deliver SIGTERM to it and Docker only stops it after 10 s.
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
