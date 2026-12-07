<?php

namespace App\Http\Resources\Obd;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * ObdDevice schema in docs/api/eapi-web.yaml, built from the sapi-vehicles response (an array).
 * Only the contract fields are returned, so nothing extra from the SAPI reaches the browser.
 */
class ObdDeviceResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'deviceId' => $this->resource['deviceId'],
            'name' => $this->resource['name'] ?? null,
            'vehicleId' => $this->resource['vehicleId'],
            'pairedAt' => $this->resource['pairedAt'],
            'lastReadingAt' => $this->resource['lastReadingAt'] ?? null,
        ];
    }
}
