<?php

namespace App\Http\Resources\Servicing;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Inspection schema in docs/api/eapi-web.yaml, built from the sapi-vehicles response (an array).
 * Only the contract fields are returned, so nothing extra from the SAPI reaches the browser.
 */
class InspectionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->resource['id'],
            'vehicleId' => $this->resource['vehicleId'],
            'date' => $this->resource['date'],
            'result' => $this->resource['result'],
            'amount' => $this->resource['amount'],
            'km' => $this->resource['km'],
            'validUntil' => $this->resource['validUntil'] ?? null,
            'deficiencies' => array_map(fn (array $deficiency) => [
                'description' => $deficiency['description'],
                'severity' => $deficiency['severity'],
            ], $this->resource['deficiencies'] ?? []),
            'createdAt' => $this->resource['createdAt'] ?? null,
        ];
    }
}
