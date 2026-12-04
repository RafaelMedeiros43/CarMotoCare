<?php

declare(strict_types=1);

namespace App\Services;

use App\Clients\VehiclesApiClient;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use JsonException;
use Throwable;

/**
 * Processa um estado recebido em app/vehicle/state e cria os alertas por km
 * (docs/mqtt/mqtt-contract.md, secções 4 e 5).
 */
final class VehicleStateService
{
    public function __construct(
        private readonly VehiclesApiClient $vehicles,
        private readonly AlertPublisher $alerts,
    ) {}

    /**
     * Nunca lança exceções: qualquer falha fica em log e o consumidor continua a correr.
     */
    public function handle(string $message): void
    {
        $state = $this->validate($message);

        if ($state === null) {
            return;
        }

        $threshold = (int) config('alerts.km_threshold', 1000);

        if ($state['nextAlertKm'] === null || $threshold < $state['nextAlertKm'] - $state['km']) {
            return;
        }

        try {
            $parts = $this->vehicles->partsNeedingKmAlert($state['vehicleId'], $threshold);
        } catch (Throwable $e) {
            Log::error(
                sprintf('Falha ao pedir as peças do veículo: %s', $e->getMessage()),
                ['vehicleId' => $state['vehicleId'], 'exception' => $e::class],
            );

            return;
        }

        // Cada peça é tratada à parte (o AlertPublisher não lança exceções): uma falha não impede as seguintes.
        foreach ($parts as $part) {
            $this->alerts->partByKm($state['vehicleId'], $part['id'], $part['name'], $part['nextKm']);
        }
    }

    /**
     * Regras S1 a S3. Devolve só os campos que a regra usa, ou null se o estado for descartado.
     *
     * @return array{vehicleId: string, km: int, nextAlertKm: int|null}|null
     */
    private function validate(string $message): ?array
    {
        try {
            $data = json_decode($message, true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->discard('S1', 'JSON inválido.');
        }

        // S1
        if (! is_array($data) || array_is_list($data)) {
            return $this->discard('S1', 'o payload não é um objeto JSON.');
        }

        // S2
        $vehicleId = $data['vehicleId'] ?? null;

        if (! is_string($vehicleId) || ! Str::isUuid($vehicleId)) {
            return $this->discard('S2', 'vehicleId ausente ou sem ser um UUID.');
        }

        // S3
        $km = $data['km'] ?? null;
        $nextAlertKm = $data['nextAlertKm'] ?? null;

        if (! is_int($km) || $km < 0) {
            return $this->discard('S3', 'km tem de ser um inteiro >= 0.');
        }

        if ($nextAlertKm !== null && (! is_int($nextAlertKm) || $nextAlertKm < 0)) {
            return $this->discard('S3', 'nextAlertKm tem de ser um inteiro >= 0 ou null.');
        }

        return ['vehicleId' => $vehicleId, 'km' => $km, 'nextAlertKm' => $nextAlertKm];
    }

    private function discard(string $rule, string $reason): null
    {
        Log::warning(sprintf('Estado descartado (%s): %s', $rule, $reason));

        return null;
    }
}
