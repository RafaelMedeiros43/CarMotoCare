<?php

namespace App\Http\Resources\Obd;

use App\Models\ObdReading;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * ObdState schema in docs/api/sapi-vehicles.yaml, built from a reading (saved, or empty when there is none).
 * Eloquent gives the NUMERIC columns as text ("89.5", "37.741700"), so they are turned into numbers: the frontend
 * does maths with them (toFixed).
 *
 * @mixin ObdReading
 */
class ObdStateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'vehicleId' => $this->vehicle_id,
            'deviceId' => $this->device_id,
            'readAt' => $this->read_at?->toIso8601ZuluString(),
            'km' => $this->km,
            'oilTemp' => $this->oil_temp === null ? null : (float) $this->oil_temp,
            // The database keeps both coordinates or none (CHECK obd_readings_gps_both_or_none).
            'gps' => $this->latitude === null ? null : [
                'latitude' => (float) $this->latitude,
                'longitude' => (float) $this->longitude,
            ],
        ];
    }
}
