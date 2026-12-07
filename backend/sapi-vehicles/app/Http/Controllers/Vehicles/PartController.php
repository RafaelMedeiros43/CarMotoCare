<?php

namespace App\Http\Controllers\Vehicles;

use App\Http\Controllers\Controller;
use App\Http\Requests\UserIdRequest;
use App\Http\Requests\Vehicles\ListPartsRequest;
use App\Http\Requests\Vehicles\UpdatePartRequest;
use App\Http\Resources\Vehicles\PartResource;
use App\Services\PartService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PartController extends Controller
{
    public function __construct(private readonly PartService $parts) {}

    /** GET /vehicles/{vehicleId}/parts */
    public function index(UserIdRequest $request, string $vehicleId): AnonymousResourceCollection
    {
        return PartResource::collection($this->parts->listForVehicle($request->userId(), $vehicleId));
    }

    /** GET /parts */
    public function filter(ListPartsRequest $request): AnonymousResourceCollection
    {
        return PartResource::collection($this->parts->filter($request->validated()));
    }

    /** PATCH /vehicles/{vehicleId}/parts/{partId} */
    public function update(UpdatePartRequest $request, string $vehicleId, string $partId): PartResource
    {
        return new PartResource($this->parts->update($request->userId(), $vehicleId, $partId, $request->validated()));
    }
}
