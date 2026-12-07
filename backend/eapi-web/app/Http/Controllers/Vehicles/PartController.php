<?php

namespace App\Http\Controllers\Vehicles;

use App\Http\Controllers\Controller;
use App\Http\Requests\Vehicles\UpdatePartRequest;
use App\Http\Resources\Vehicles\PartResource;
use App\Services\PartService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PartController extends Controller
{
    public function __construct(private readonly PartService $parts) {}

    /** GET /vehicles/{vehicleId}/parts */
    public function index(Request $request, string $vehicleId): AnonymousResourceCollection
    {
        return PartResource::collection(
            $this->parts->listForVehicle($request->user()->id, $vehicleId)
        );
    }

    /** PATCH /vehicles/{vehicleId}/parts/{partId} */
    public function update(UpdatePartRequest $request, string $vehicleId, string $partId): PartResource
    {
        return new PartResource(
            $this->parts->update($request->user()->id, $vehicleId, $partId, $request->validated())
        );
    }
}
