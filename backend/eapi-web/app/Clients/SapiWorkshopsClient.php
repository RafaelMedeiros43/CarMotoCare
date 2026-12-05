<?php

namespace App\Clients;

use App\Exceptions\ProblemException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * HTTP client for the sapi-workshops System API (docs/api/sapi-workshops.yaml).
 *
 * Workshops are the same for every user, so no X-User-Id is sent.
 * A 400 from the SAPI is rethrown with the same title, detail and field errors.
 * Anything else (Overpass down, SAPI down, timeout, 5xx) becomes a 502.
 */
class SapiWorkshopsClient
{
    /**
     * GET /workshops
     *
     * @param  array{lat?: mixed, lon?: mixed, radiusKm?: mixed, type?: mixed, q?: mixed}  $query
     * @return array<int, array<string, mixed>>
     */
    public function search(array $query): array
    {
        try {
            // 30 s: the SAPI may try two Overpass servers before answering.
            $response = Http::baseUrl(rtrim((string) config('services.sapi_workshops.url'), '/'))
                ->acceptJson()
                ->connectTimeout(2)
                ->timeout(30)
                ->get('/workshops', $query);
        } catch (ConnectionException) {
            throw $this->unavailable();
        }

        if ($response->successful()) {
            return $response->json() ?? [];
        }

        if ($response->status() === 400) {
            $problem = $response->json();
            $problem = is_array($problem) ? $problem : [];

            throw new ProblemException(
                400,
                (string) ($problem['title'] ?? 'Pedido inválido'),
                isset($problem['detail']) ? (string) $problem['detail'] : null,
                is_array($problem['errors'] ?? null) ? $problem['errors'] : [],
            );
        }

        // 502 is the contract's answer when the Overpass API is down; any other status is unexpected.
        if ($response->status() !== 502) {
            report("sapi-workshops returned an unexpected status {$response->status()}");
        }

        throw $this->unavailable();
    }

    private function unavailable(): ProblemException
    {
        return new ProblemException(
            502,
            'Serviço indisponível',
            'O serviço de oficinas não está disponível. Tente novamente dentro de instantes.',
        );
    }
}
