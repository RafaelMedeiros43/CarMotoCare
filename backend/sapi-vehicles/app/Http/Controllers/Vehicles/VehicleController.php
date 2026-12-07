<?php

namespace App\Http\Controllers\Vehicles;

use App\Http\Controllers\Controller;
use App\Http\Requests\UserIdRequest;
use App\Http\Requests\Vehicles\CreateVehicleRequest;
use App\Http\Requests\Vehicles\ListVehiclesRequest;
use App\Http\Requests\Vehicles\UpdateMileageRequest;
use App\Http\Requests\Vehicles\UpdateVehicleRequest;
use App\Http\Resources\Vehicles\MileageResultResource;
use App\Http\Resources\Vehicles\VehicleResource;
use App\Services\VehicleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class VehicleController extends Controller
{
    public function __construct(private readonly VehicleService $vehicles) {}

    /** GET /vehicles */
    public function index(ListVehiclesRequest $request): JsonResponse
    {
        [$vehicles, $total] = $this->vehicles->list(
            $request->userId(),
            $request->validated('type'),
            (int) $request->validated('limit', ListVehiclesRequest::DEFAULT_LIMIT),
            (int) $request->validated('offset', 0),
        );

        return VehicleResource::collection($vehicles)
            ->response()
            ->header('X-Total-Count', $total);
    }

    /** POST /vehicles */
    public function store(CreateVehicleRequest $request): JsonResponse
    {
        $vehicle = $this->vehicles->create($request->userId(), $request->validated());

        return (new VehicleResource($vehicle))->response()->setStatusCode(201);
    }

    /** GET /vehicles/{vehicleId} */
    public function show(UserIdRequest $request, string $vehicleId): VehicleResource
    {
        return new VehicleResource($this->vehicles->find($request->userId(), $vehicleId));
    }

    /** PATCH /vehicles/{vehicleId} */
    public function update(UpdateVehicleRequest $request, string $vehicleId): VehicleResource
    {
        return new VehicleResource($this->vehicles->update($request->userId(), $vehicleId, $request->validated()));
    }

    /** PUT /vehicles/{vehicleId}/mileage */
    public function updateMileage(UpdateMileageRequest $request, string $vehicleId): MileageResultResource
    {
        return new MileageResultResource(
            $this->vehicles->updateMileage($request->userId(), $vehicleId, (int) $request->validated('km'))
        );
    }

    /** DELETE /vehicles/{vehicleId} */
    public function destroy(UserIdRequest $request, string $vehicleId): Response
    {
        $this->vehicles->delete($request->userId(), $vehicleId);

        return response()->noContent();
    }
}
