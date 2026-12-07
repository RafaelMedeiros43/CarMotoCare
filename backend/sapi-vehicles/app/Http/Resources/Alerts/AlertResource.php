<?php

namespace App\Http\Resources\Alerts;

use App\Models\Alert;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Alert schema in docs/api/sapi-vehicles.yaml. userId and kmRemaining come from the vehicle (never stored, D6):
 * load the "vehicle" relation to avoid one query per alert.
 *
 * @mixin Alert
 */
class AlertResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'vehicleId' => $this->vehicle_id,
            // The microservice uses it in app/alert/created, so the eapi-web picks the WebSocket channel.
            'userId' => $this->vehicle->user_id,
            'type' => $this->type,
            'trigger' => $this->trigger,
            'status' => $this->status,
            'title' => $this->title,
            'partId' => $this->part_id,
            'deadlineId' => $this->deadline_id,
            'dueDate' => $this->due_date?->toDateString(),
            'targetKm' => $this->target_km,
            'kmRemaining' => $this->km_remaining,
            'createdAt' => $this->created_at->toIso8601ZuluString(),
            'closedAt' => $this->closed_at?->toIso8601ZuluString(),
        ];
    }
}
