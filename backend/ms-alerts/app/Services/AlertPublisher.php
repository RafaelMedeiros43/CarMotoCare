<?php

declare(strict_types=1);

namespace App\Services;

use App\Clients\VehiclesApiClient;
use App\Contracts\MqttPublisherInterface;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cria um alerta na SAPI (POST /alerts) e anuncia-o em app/alert/created (docs/mqtt/mqtt-contract.md, secções 4
 * a 6). Usado pelo consumidor dos estados (alertas por km) e pela tarefa diária.
 */
final class AlertPublisher
{
    public const CREATED = 'created';

    /** 409: já há um alerta aberto para a peça ou o prazo, que já foi anunciado. */
    public const EXISTING = 'existing';

    public const FAILED = 'failed';

    /** Campos do Alert da SAPI que não vão no app/alert/created. */
    private const NOT_PUBLISHED = ['id', 'status', 'closedAt'];

    private const DEADLINE_TITLES = ['IUC' => 'IUC', 'SEGURO' => 'Seguro', 'INSPECAO' => 'Inspeção'];

    public function __construct(
        private readonly VehiclesApiClient $vehicles,
        private readonly MqttPublisherInterface $publisher,
    ) {}

    /**
     * @return self::CREATED|self::EXISTING|self::FAILED
     */
    public function partByKm(string $vehicleId, string $partId, string $title, int $targetKm): string
    {
        return $this->createAndPublish([
            'vehicleId' => $vehicleId,
            'type' => 'MANUTENCAO',
            'trigger' => 'KM',
            'title' => $title,
            'partId' => $partId,
            'targetKm' => $targetKm,
        ]);
    }

    /**
     * Sem targetKm, mesmo que a peça também tenha limite em km: a página de Lembretes trata como alerta por km
     * todo o alerta que o tenha.
     *
     * @return self::CREATED|self::EXISTING|self::FAILED
     */
    public function partByDate(string $vehicleId, string $partId, string $title, string $dueDate): string
    {
        return $this->createAndPublish([
            'vehicleId' => $vehicleId,
            'type' => 'MANUTENCAO',
            'trigger' => 'DATA',
            'title' => $title,
            'partId' => $partId,
            'dueDate' => $dueDate,
        ]);
    }

    /**
     * @param  'IUC'|'SEGURO'|'INSPECAO'  $type
     * @return self::CREATED|self::EXISTING|self::FAILED
     */
    public function deadline(string $vehicleId, string $deadlineId, string $type, string $dueDate): string
    {
        return $this->createAndPublish([
            'vehicleId' => $vehicleId,
            'type' => $type,
            'trigger' => 'DATA',
            'title' => self::DEADLINE_TITLES[$type],
            'deadlineId' => $deadlineId,
            'dueDate' => $dueDate,
        ]);
    }

    /**
     * Nunca lança exceções: cada alerta é tratado à parte e uma falha fica em log.
     *
     * @param  array<string, mixed>  $body  schema AlertCreate
     * @return self::CREATED|self::EXISTING|self::FAILED
     */
    private function createAndPublish(array $body): string
    {
        try {
            $alert = $this->vehicles->createAlert($body);

            if ($alert === null) {
                return self::EXISTING;
            }

            $payload = ['alertId' => $alert['id']] + array_diff_key($alert, array_flip(self::NOT_PUBLISHED));

            $this->publisher->publish(
                (string) config('mqtt.topics.alert_created', 'app/alert/created'),
                json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                1,
                false,
            );

            return self::CREATED;
        } catch (Throwable $e) {
            Log::error(
                sprintf('Falha ao criar ou publicar o alerta: %s', $e->getMessage()),
                array_intersect_key($body, array_flip(['vehicleId', 'partId', 'deadlineId'])) + ['exception' => $e::class],
            );

            return self::FAILED;
        }
    }
}
