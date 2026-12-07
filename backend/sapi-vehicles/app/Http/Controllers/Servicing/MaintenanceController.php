<?php

namespace App\Http\Controllers\Servicing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Servicing\CreateMaintenanceRequest;
use App\Http\Requests\Servicing\UpdateMaintenanceRequest;
use App\Http\Requests\UserIdRequest;
use App\Http\Resources\Servicing\MaintenanceResource;
use App\Services\MaintenanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MaintenanceController extends Controller
{
    public function __construct(private readonly MaintenanceService $maintenances) {}

    /** GET /vehicles/{vehicleId}/maintenances */
    public function index(UserIdRequest $request, string $vehicleId): AnonymousResourceCollection
    {
        return MaintenanceResource::collection($this->maintenances->listForVehicle($request->userId(), $vehicleId));
    }

    /** POST /vehicles/{vehicleId}/maintenances */
    public function store(CreateMaintenanceRequest $request, string $vehicleId): JsonResponse
    {
        [$maintenance, $closedAlertIds] = $this->maintenances->create($request->userId(), $vehicleId, $request->validated());

        // MaintenanceCreated: the maintenance plus the alerts closed by it.
        return response()->json(
            [...(new MaintenanceResource($maintenance))->resolve($request), 'closedAlertIds' => $closedAlertIds],
            201,
        );
    }

    /** GET /vehicles/{vehicleId}/maintenances/{maintenanceId} */
    public function show(UserIdRequest $request, string $vehicleId, string $maintenanceId): MaintenanceResource
    {
        return new MaintenanceResource($this->maintenances->find($request->userId(), $vehicleId, $maintenanceId));
    }

    /** PATCH /vehicles/{vehicleId}/maintenances/{maintenanceId} */
    public function update(UpdateMaintenanceRequest $request, string $vehicleId, string $maintenanceId): MaintenanceResource
    {
        return new MaintenanceResource(
            $this->maintenances->update($request->userId(), $vehicleId, $maintenanceId, $request->validated())
        );
    }
}
