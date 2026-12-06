<?php

namespace App\Clients;

use Illuminate\Http\Client\PendingRequest;

/**
 * HTTP client for the sapi-workshops System API (docs/api/sapi-workshops.yaml).
 *
 * Workshops are the same for every user, so no X-User-Id is sent.
 * A 400 from the SAPI is rethrown with the same title, detail and field errors.
 * Anything else (Overpass down, SAPI down, timeout, 5xx) becomes a 502.
 */
class SapiWorkshopsClient extends SapiClient
{
    protected string $config = 'services.sapi_workshops.url';

    protected array $passthrough = [400];

    // 30 s: the SAPI may try two Overpass servers before answering.
    protected int $timeout = 30;

    protected string $unavailable = 'O serviço de oficinas não está disponível. Tente novamente dentro de instantes.';

    /**
     * GET /workshops
     *
     * @param  array{lat?: mixed, lon?: mixed, radiusKm?: mixed, type?: mixed, q?: mixed}  $query
     * @return array<int, array<string, mixed>>
     */
    public function search(array $query): array
    {
        return $this->request(fn (PendingRequest $http) => $http->get('/workshops', $query))->json() ?? [];
    }
}
