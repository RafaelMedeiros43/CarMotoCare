<?php

namespace App\Http\Resources\Alerts;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Alert schema in docs/api/eapi-web.yaml, built from the sapi-vehicles response (an array).
 * Only the contract fields are returned, so the userId and anything extra from the SAPI do not reach the browser.
 * Every key is always present, null when there is no value.
 */
class AlertResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource['id'],
            'vehicleId' => $this->resource['vehicleId'],
            'type' => $this->resource['type'],
            'trigger' => $this->resource['trigger'],
            'status' => $this->resource['status'],
            'title' => $this->resource['title'],
            'partId' => $this->resource['partId'] ?? null,
            'deadlineId' => $this->resource['deadlineId'] ?? null,
            'dueDate' => $this->resource['dueDate'] ?? null,
            'targetKm' => $this->resource['targetKm'] ?? null,
            'kmRemaining' => $this->resource['kmRemaining'] ?? null,
            'createdAt' => $this->resource['createdAt'],
            'closedAt' => $this->resource['closedAt'] ?? null,
        ];
    }
}
