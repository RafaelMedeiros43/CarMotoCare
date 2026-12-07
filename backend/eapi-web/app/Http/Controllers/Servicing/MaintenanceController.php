<?php

namespace App\Http\Controllers\Servicing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Servicing\CreateMaintenanceRequest;
use App\Http\Requests\Servicing\UpdateMaintenanceRequest;
use App\Http\Resources\Servicing\MaintenanceResource;
use App\Services\MaintenanceService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class MaintenanceController extends Controller
{
    public function __construct(private readonly MaintenanceService $maintenances) {}

    /** GET /vehicles/{vehicleId}/maintenances */
    public function index(Request $request, string $vehicleId): AnonymousResourceCollection
    {
        return MaintenanceResource::collection($this->maintenances->list($request->user()->id, $vehicleId));
    }

    /** POST /vehicles/{vehicleId}/maintenances */
    public function store(CreateMaintenanceRequest $request, string $vehicleId): JsonResponse
    {
        $created = $this->maintenances->create($request->user()->id, $vehicleId, $request->validated());

        // MaintenanceCreated: the maintenance plus the alerts closed by it.
        return response()->json(
            [...(new MaintenanceResource($created))->resolve($request), 'closedAlertIds' => $created['closedAlertIds'] ?? []],
            201,
        );
    }

    /** GET /vehicles/{vehicleId}/maintenances/{maintenanceId} */
    public function show(Request $request, string $vehicleId, string $maintenanceId): MaintenanceResource
    {
        return new MaintenanceResource($this->maintenances->find($request->user()->id, $vehicleId, $maintenanceId));
    }

    /** PATCH /vehicles/{vehicleId}/maintenances/{maintenanceId} */
    public function update(UpdateMaintenanceRequest $request, string $vehicleId, string $maintenanceId): MaintenanceResource
    {
        return new MaintenanceResource(
            $this->maintenances->update($request->user()->id, $vehicleId, $maintenanceId, $request->validated())
        );
    }
}
