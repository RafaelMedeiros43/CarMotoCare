<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateReadingRequest;
use App\Http\Requests\ShowVehicleRequest;
use App\Http\Resources\ObdStateResource;
use App\Services\ObdReadingService;

class ObdReadingController extends Controller
{
    public function __construct(private readonly ObdReadingService $readings) {}

    /** POST /vehicles/{vehicleId}/readings: 201, because the resource is a model that was just created. */
    public function store(CreateReadingRequest $request, string $vehicleId): ObdStateResource
    {
        return new ObdStateResource($this->readings->store($request->userId(), $vehicleId, $request->validated()));
    }

    /** GET /vehicles/{vehicleId}/readings/latest: 200, also without readings (an unsaved reading). */
    public function latest(ShowVehicleRequest $request, string $vehicleId): ObdStateResource
    {
        return new ObdStateResource($this->readings->latest($request->userId(), $vehicleId));
    }
}
