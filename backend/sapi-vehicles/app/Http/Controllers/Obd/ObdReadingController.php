<?php

namespace App\Http\Controllers\Obd;

use App\Http\Controllers\Controller;
use App\Http\Requests\Obd\CreateReadingRequest;
use App\Http\Requests\UserIdRequest;
use App\Http\Resources\Obd\ObdStateResource;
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
    public function latest(UserIdRequest $request, string $vehicleId): ObdStateResource
    {
        return new ObdStateResource($this->readings->latest($request->userId(), $vehicleId));
    }
}
