<?php

namespace App\Http\Controllers\Obd;

use App\Http\Controllers\Controller;
use App\Http\Requests\Obd\PairObdDeviceRequest;
use App\Http\Resources\Obd\ObdDeviceResource;
use App\Services\ObdDeviceService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ObdDeviceController extends Controller
{
    public function __construct(private readonly ObdDeviceService $devices) {}

    /** PUT /vehicles/{vehicleId}/obd-device */
    public function pair(PairObdDeviceRequest $request, string $vehicleId): ObdDeviceResource
    {
        return new ObdDeviceResource($this->devices->pair($request->user()->id, $vehicleId, $request->validated()));
    }

    /** GET /vehicles/{vehicleId}/obd-device */
    public function show(Request $request, string $vehicleId): ObdDeviceResource
    {
        return new ObdDeviceResource($this->devices->find($request->user()->id, $vehicleId));
    }

    /** DELETE /vehicles/{vehicleId}/obd-device */
    public function destroy(Request $request, string $vehicleId): Response
    {
        $this->devices->unpair($request->user()->id, $vehicleId);

        return response()->noContent();
    }
}
