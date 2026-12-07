<?php

namespace App\Http\Resources\Servicing;

use App\Models\Inspection;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Inspection schema in docs/api/sapi-vehicles.yaml. Needs the "deficiencies" relation loaded (InspectionService
 * does it). The amount is NUMERIC(10,2) and arrives as text ("35.50"); the contract says number.
 *
 * @mixin Inspection
 */
class InspectionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'vehicleId' => $this->vehicle_id,
            'date' => $this->date->toDateString(),
            'result' => $this->result,
            'amount' => (float) $this->amount,
            'km' => $this->km,
            'validUntil' => $this->valid_until?->toDateString(),
            'deficiencies' => $this->deficiencies->map(fn ($deficiency) => [
                'description' => $deficiency->description,
                'severity' => $deficiency->severity,
            ])->all(),
            'createdAt' => $this->created_at?->toIso8601ZuluString(),
        ];
    }
}
