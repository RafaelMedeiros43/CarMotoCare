<?php

namespace App\Http\Controllers;

use App\Http\Requests\PairObdDeviceRequest;
use App\Http\Requests\ShowVehicleRequest;
use App\Http\Resources\ObdDeviceLookupResource;
use App\Http\Resources\ObdDeviceResource;
use App\Services\ObdDeviceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class ObdDeviceController extends Controller
{
    public function __construct(private readonly ObdDeviceService $devices) {}

    /** PUT /vehicles/{vehicleId}/obd-device */
    public function pair(PairObdDeviceRequest $request, string $vehicleId): JsonResponse
    {
        $device = $this->devices->pair(
            $vehicleId,
            $request->userId(),
            $request->validated('deviceId'),
            $request->validated('name'),
        );

        // Always 200: a newly created model would otherwise be answered with 201, and the contract says 200.
        return (new ObdDeviceResource($device))->response()->setStatusCode(200);
    }

    /** GET /vehicles/{vehicleId}/obd-device */
    public function show(ShowVehicleRequest $request, string $vehicleId): ObdDeviceResource
    {
        return new ObdDeviceResource($this->devices->find($vehicleId, $request->userId()));
    }

    /** DELETE /vehicles/{vehicleId}/obd-device */
    public function destroy(ShowVehicleRequest $request, string $vehicleId): Response
    {
        $this->devices->unpair($vehicleId, $request->userId());

        return response()->noContent();
    }

    /** GET /obd-devices/{deviceId} */
    public function lookup(string $deviceId): ObdDeviceLookupResource
    {
        return new ObdDeviceLookupResource($this->devices->lookup($deviceId));
    }
}
