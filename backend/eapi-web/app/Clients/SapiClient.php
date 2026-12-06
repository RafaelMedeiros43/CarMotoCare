<?php

namespace App\Clients;

use App\Exceptions\ProblemException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * What every System API client has in common: the HTTP call and its errors.
 *
 * Problem responses with one of the passthrough statuses are rethrown as ProblemException with the same status,
 * title, detail and field errors, so the browser sees the SAPI's message.
 * Anything else (SAPI down, timeout, 5xx) becomes a 502.
 */
abstract class SapiClient
{
    /** Config key of the SAPI URL (config/services.php), e.g. "services.sapi_vehicles.url". */
    protected string $config;

    /**
     * Statuses the SAPI uses for business errors; they are passed on to the browser as they are.
     *
     * @var array<int, int>
     */
    protected array $passthrough;

    /** Detail of the 502 sent to the browser. */
    protected string $unavailable;

    /** Seconds to wait for the answer. */
    protected int $timeout = 5;

    /**
     * @param  callable(PendingRequest): Response  $call
     * @param  array<string, string>  $headers  extra headers of this call
     */
    protected function request(callable $call, array $headers = []): Response
    {
        $http = Http::baseUrl(rtrim((string) config($this->config), '/'))
            ->acceptJson()
            ->withHeaders($headers)
            ->connectTimeout(2)
            ->timeout($this->timeout);

        try {
            $response = $call($http);
        } catch (ConnectionException) {
            throw $this->unavailableProblem();
        }

        if ($response->successful()) {
            return $response;
        }

        if (in_array($response->status(), $this->passthrough, true)) {
            $problem = $response->json();
            $problem = is_array($problem) ? $problem : [];

            throw new ProblemException(
                $response->status(),
                (string) ($problem['title'] ?? 'Erro'),
                isset($problem['detail']) ? (string) $problem['detail'] : null,
                is_array($problem['errors'] ?? null) ? $problem['errors'] : [],
            );
        }

        // 5xx or an unexpected status: the SAPI is not working as its contract says.
        report("{$this->config} returned an unexpected status {$response->status()}");

        throw $this->unavailableProblem();
    }

    private function unavailableProblem(): ProblemException
    {
        return new ProblemException(502, 'Serviço indisponível', $this->unavailable);
    }
}
