<?php

namespace App\Http\Resources\Obd;

use App\Models\ObdDevice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * ObdDeviceLookup schema in docs/api/sapi-vehicles.yaml: what the OBD microservice needs to save a reading
 * (the vehicle) and to notify the owner (the user).
 *
 * @mixin ObdDevice
 */
class ObdDeviceLookupResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'deviceId' => $this->device_id,
            'vehicleId' => $this->vehicle_id,
            'userId' => $this->vehicle->user_id,
        ];
    }
}
