<?php

namespace App\Services;

use App\Events\AlertCreated;
use App\Http\Resources\Alerts\AlertResource;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Forwards one app/alert/created message to the browser of its user (docs/mqtt/mqtt-contract.md, section 5,
 * EAPI side). Called by the alerts:listen command for each message. The EAPI stores nothing.
 */
class AlertForwardService
{
    public function handle(string $message): void
    {
        $data = json_decode($message, true);

        // A1: a valid JSON object.
        if (! is_array($data)) {
            $this->discard('A1', 'não é um objeto JSON válido');

            return;
        }

        // A2: alertId and userId are UUIDs. The userId chooses the channel, so a wrong one must never be used.
        if (! Str::isUuid($data['alertId'] ?? null) || ! Str::isUuid($data['userId'] ?? null)) {
            $this->discard('A2', 'alertId ou userId não é um UUID');

            return;
        }

        // Same shape as GET /alerts: the AlertResource keeps only the contract fields (no userId) and a new
        // alert is always open.
        $alert = (new AlertResource(
            ['id' => $data['alertId'], 'status' => 'ABERTO', 'closedAt' => null] + $data,
        ))->resolve();

        AlertCreated::dispatch($data['userId'], $alert);
    }

    private function discard(string $rule, string $reason): void
    {
        Log::warning(sprintf('Alerta descartado (%s): %s', $rule, $reason));
    }
}
