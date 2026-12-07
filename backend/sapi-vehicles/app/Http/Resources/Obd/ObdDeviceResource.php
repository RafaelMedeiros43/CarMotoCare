<?php

namespace App\Http\Resources\Obd;

use App\Models\ObdDevice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * ObdDevice schema in docs/api/sapi-vehicles.yaml.
 *
 * @mixin ObdDevice
 */
class ObdDeviceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'deviceId' => $this->device_id,
            'vehicleId' => $this->vehicle_id,
            'name' => $this->name,
            'pairedAt' => $this->paired_at->toIso8601ZuluString(),
            // Null until the OBD microservice sends the first reading.
            'lastReadingAt' => $this->last_reading_at?->toIso8601ZuluString(),
        ];
    }
}
