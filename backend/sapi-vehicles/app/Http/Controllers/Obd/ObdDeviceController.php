<?php

namespace App\Http\Controllers\Obd;

use App\Http\Controllers\Controller;
use App\Http\Requests\Obd\PairObdDeviceRequest;
use App\Http\Requests\UserIdRequest;
use App\Http\Resources\Obd\ObdDeviceLookupResource;
use App\Http\Resources\Obd\ObdDeviceResource;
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
            $request->userId(),
            $vehicleId,
            $request->validated('deviceId'),
            $request->validated('name'),
        );

        // Always 200: a newly created model would otherwise be answered with 201, and the contract says 200.
        return (new ObdDeviceResource($device))->response()->setStatusCode(200);
    }

    /** GET /vehicles/{vehicleId}/obd-device */
    public function show(UserIdRequest $request, string $vehicleId): ObdDeviceResource
    {
        return new ObdDeviceResource($this->devices->find($request->userId(), $vehicleId));
    }

    /** DELETE /vehicles/{vehicleId}/obd-device */
    public function destroy(UserIdRequest $request, string $vehicleId): Response
    {
        $this->devices->unpair($request->userId(), $vehicleId);

        return response()->noContent();
    }

    /** GET /obd-devices/{deviceId} */
    public function lookup(string $deviceId): ObdDeviceLookupResource
    {
        return new ObdDeviceLookupResource($this->devices->lookup($deviceId));
    }
}
