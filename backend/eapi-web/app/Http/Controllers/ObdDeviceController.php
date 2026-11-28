<?php

namespace App\Http\Controllers;

use App\Http\Requests\PairObdDeviceRequest;
use App\Http\Resources\ObdDeviceResource;
use App\Services\ObdDeviceService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class ObdDeviceController extends Controller
{
    public function __construct(private readonly ObdDeviceService $devices) {}

    /** PUT /vehicles/{vehicleId}/obd-device */
    public function pair(PairObdDeviceRequest $request, string $vehicleId): ObdDeviceResource
    {
        return new ObdDeviceResource($this->devices->pair($this->userId($request), $vehicleId, $request->validated()));
    }

    /** GET /vehicles/{vehicleId}/obd-device */
    public function show(Request $request, string $vehicleId): ObdDeviceResource
    {
        return new ObdDeviceResource($this->devices->find($this->userId($request), $vehicleId));
    }

    /** DELETE /vehicles/{vehicleId}/obd-device */
    public function destroy(Request $request, string $vehicleId): Response
    {
        $this->devices->unpair($this->userId($request), $vehicleId);

        return response()->noContent();
    }

    /** The user id set by the auth.jwt middleware: the only source of the user. */
    private function userId(Request $request): string
    {
        return $request->attributes->get('userId');
    }
}
