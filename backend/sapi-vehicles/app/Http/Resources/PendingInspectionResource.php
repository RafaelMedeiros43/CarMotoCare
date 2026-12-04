<?php

namespace App\Http\Resources;

use App\Models\Deadline;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * PendingInspection schema in docs/api/sapi-vehicles.yaml: a pending INSPECAO deadline and its vehicle (with the
 * owner, so the alerts microservice knows who to warn). Needs the "vehicle" relation loaded.
 *
 * @mixin Deadline
 */
class PendingInspectionResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $vehicle = $this->vehicle;

        return [
            'deadline' => (new DeadlineResource($this->resource))->resolve($request),
            'vehicle' => [
                'id' => $vehicle->id,
                'userId' => $vehicle->user_id,
                'type' => $vehicle->type,
                'brand' => $vehicle->brand,
                'model' => $vehicle->model,
                'plate' => $vehicle->plate,
                'km' => $vehicle->km,
            ],
        ];
    }
}
