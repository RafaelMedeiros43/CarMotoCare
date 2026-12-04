<?php

declare(strict_types=1);

namespace App\Clients;

use App\Exceptions\VehiclesApiException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Cliente HTTP da SAPI Veículos (docs/api/sapi-vehicles.yaml). Os microserviços não enviam X-User-Id.
 */
final class VehiclesApiClient
{
    /**
     * GET /parts?vehicleId&kmRemainingLte&openAlert=false: as peças do veículo que precisam de alerta por km.
     *
     * @return array<int, array{id: string, name: string, nextKm: int}>
     *
     * @throws VehiclesApiException
     */
    public function partsNeedingKmAlert(string $vehicleId, int $kmRemainingLte): array
    {
        $response = $this->send(fn (): Response => $this->http()->get('/parts', [
            'vehicleId' => $vehicleId,
            'kmRemainingLte' => $kmRemainingLte,
            'openAlert' => 'false',
        ]));

        $this->ensureSuccessful($response, 'GET /parts');

        $data = $response->json();

        if (! is_array($data) || ! array_is_list($data)) {
            throw new VehiclesApiException('GET /parts devolveu uma resposta inválida.');
        }

        $parts = [];

        foreach ($data as $part) {
            if (! is_array($part) || ! is_string($part['id'] ?? null) || ! is_string($part['name'] ?? null) || ! is_int($part['nextKm'] ?? null)) {
                throw new VehiclesApiException('GET /parts devolveu uma peça inválida.');
            }

            $parts[] = ['id' => $part['id'], 'name' => $part['name'], 'nextKm' => $part['nextKm']];
        }

        return $parts;
    }

    /**
     * POST /alerts (schema AlertCreate) de uma peça, por km.
     *
     * @return array<string, mixed>|null o Alert criado (201), ou null se já havia um alerta aberto (409)
     *
     * @throws VehiclesApiException
     */
    public function createKmAlert(string $vehicleId, string $partId, string $title, int $targetKm): ?array
    {
        $response = $this->send(fn (): Response => $this->http()->post('/alerts', [
            'vehicleId' => $vehicleId,
            'type' => 'MANUTENCAO',
            'trigger' => 'KM',
            'title' => $title,
            'partId' => $partId,
            'targetKm' => $targetKm,
        ]));

        if ($response->status() === 409) {
            return null;
        }

        $this->ensureSuccessful($response, 'POST /alerts');

        $data = $response->json();

        if (! is_array($data) || ! is_string($data['id'] ?? null) || ! is_string($data['userId'] ?? null)) {
            throw new VehiclesApiException('POST /alerts devolveu uma resposta inválida.');
        }

        return $data;
    }

    private function http(): PendingRequest
    {
        return Http::baseUrl(rtrim((string) config('services.sapi_vehicles.url'), '/'))
            ->acceptJson()
            ->asJson()
            ->timeout(max(1, (int) config('services.sapi_vehicles.timeout', 5)));
    }

    /**
     * @param  callable(): Response  $request
     *
     * @throws VehiclesApiException
     */
    private function send(callable $request): Response
    {
        try {
            return $request();
        } catch (ConnectionException $e) {
            throw new VehiclesApiException(
                'Não foi possível contactar a SAPI Veículos: '.$e->getMessage(),
                0,
                $e,
            );
        }
    }

    /**
     * @throws VehiclesApiException
     */
    private function ensureSuccessful(Response $response, string $operation): void
    {
        if (! $response->successful()) {
            throw new VehiclesApiException(
                sprintf('%s devolveu o estado HTTP %d.', $operation, $response->status()),
                $response->status(),
            );
        }
    }
}
