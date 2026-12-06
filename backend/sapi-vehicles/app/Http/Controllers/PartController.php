<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListPartsRequest;
use App\Http\Requests\ShowVehicleRequest;
use App\Http\Requests\UpdatePartRequest;
use App\Http\Resources\PartResource;
use App\Services\PartService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PartController extends Controller
{
    public function __construct(private readonly PartService $parts) {}

    /** GET /vehicles/{vehicleId}/parts */
    public function index(ShowVehicleRequest $request, string $vehicleId): AnonymousResourceCollection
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
