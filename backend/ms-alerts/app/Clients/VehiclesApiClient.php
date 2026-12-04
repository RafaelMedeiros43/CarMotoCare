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
     * GET /deadlines?dueBefore: os prazos pendentes (IUC, seguro, inspeção) de todos os veículos até essa data,
     * incluindo os já vencidos e os que já têm alerta aberto.
     *
     * @return array<int, array{id: string, vehicleId: string, type: 'IUC'|'SEGURO'|'INSPECAO', dueDate: string}>
     *
     * @throws VehiclesApiException
     */
    public function pendingDeadlines(string $dueBefore): array
    {
        return $this->list('/deadlines', ['dueBefore' => $dueBefore], [
            'id' => 'is_string',
            'vehicleId' => 'is_string',
            'type' => fn (mixed $type): bool => in_array($type, ['IUC', 'SEGURO', 'INSPECAO'], true),
            'dueDate' => 'is_string',
        ]);
    }

    /**
     * GET /parts?dueWithinDays&openAlert=false: as peças de todos os veículos com data prevista até daqui a N dias
     * (incluindo as vencidas) e sem alerta aberto.
     *
     * @return array<int, array{id: string, vehicleId: string, name: string, nextDate: string}>
     *
     * @throws VehiclesApiException
     */
    public function partsDueWithinDays(int $days): array
    {
        return $this->list('/parts', ['dueWithinDays' => $days, 'openAlert' => 'false'], [
            'id' => 'is_string',
            'vehicleId' => 'is_string',
            'name' => 'is_string',
            'nextDate' => 'is_string',
        ]);
    }

    /**
     * GET /parts?vehicleId&kmRemainingLte&openAlert=false: as peças que precisam de alerta por km, de um veículo
     * ou, sem vehicleId, de todos (verificação da tarefa diária).
     *
     * @return array<int, array{id: string, vehicleId: string, name: string, nextKm: int}>
     *
     * @throws VehiclesApiException
     */
    public function partsNeedingKmAlert(?string $vehicleId, int $kmRemainingLte): array
    {
        $query = ['kmRemainingLte' => $kmRemainingLte, 'openAlert' => 'false'];

        if ($vehicleId !== null) {
            $query = ['vehicleId' => $vehicleId] + $query;
        }

        return $this->list('/parts', $query, [
            'id' => 'is_string',
            'vehicleId' => 'is_string',
            'name' => 'is_string',
            'nextKm' => 'is_int',
        ]);
    }

    /**
     * POST /alerts com o corpo dado (schema AlertCreate).
     *
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>|null o Alert criado (201), ou null se já havia um alerta aberto (409)
     *
     * @throws VehiclesApiException
     */
    public function createAlert(array $body): ?array
    {
        $response = $this->send(fn (): Response => $this->http()->post('/alerts', $body));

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

    /**
     * Pede uma lista e devolve, de cada item, só os campos dados. Um item sem um dos campos (ou com um valor que não
     * passa a sua verificação) descarta a resposta inteira.
     *
     * @param  array<string, mixed>  $query
     * @param  array<string, callable(mixed): bool>  $fields  campo => verificação do valor
     * @return array<int, array<string, mixed>>
     *
     * @throws VehiclesApiException
     */
    private function list(string $path, array $query, array $fields): array
    {
        $response = $this->send(fn (): Response => $this->http()->get($path, $query));

        $this->ensureSuccessful($response, 'GET '.$path);

        $data = $response->json();

        if (! is_array($data) || ! array_is_list($data)) {
            throw new VehiclesApiException(sprintf('GET %s devolveu uma resposta inválida.', $path));
        }

        $items = [];

        foreach ($data as $item) {
            $picked = [];

            foreach ($fields as $field => $isValid) {
                if (! is_array($item) || ! $isValid($item[$field] ?? null)) {
                    throw new VehiclesApiException(sprintf('GET %s devolveu um item sem %s válido.', $path, $field));
                }

                $picked[$field] = $item[$field];
            }

            $items[] = $picked;
        }

        return $items;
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
