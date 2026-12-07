<?php

namespace App\Http\Resources\Obd;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * ObdState schema in docs/api/eapi-web.yaml, built from the sapi-vehicles response (an array).
 * Only the contract fields are returned, also inside gps, so nothing extra from the SAPI reaches the browser.
 * Every key is always present, null when there is no value: the frontend checks deviceId and readAt.
 */
class ObdStateResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $gps = $this->resource['gps'] ?? null;

        return [
            'vehicleId' => $this->resource['vehicleId'],
            'deviceId' => $this->resource['deviceId'] ?? null,
            'readAt' => $this->resource['readAt'] ?? null,
            'km' => $this->resource['km'] ?? null,
            'oilTemp' => $this->resource['oilTemp'] ?? null,
            'gps' => is_array($gps) ? ['latitude' => $gps['latitude'], 'longitude' => $gps['longitude']] : null,
        ];
    }
}
