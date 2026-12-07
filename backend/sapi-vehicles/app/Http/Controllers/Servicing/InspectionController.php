<?php

namespace App\Http\Controllers\Servicing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Servicing\CreateInspectionRequest;
use App\Http\Requests\UserIdRequest;
use App\Http\Resources\Costs\DeadlineResource;
use App\Http\Resources\Servicing\InspectionResource;
use App\Services\InspectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class InspectionController extends Controller
{
    public function __construct(private readonly InspectionService $inspections) {}

    /** GET /vehicles/{vehicleId}/inspections */
    public function index(UserIdRequest $request, string $vehicleId): AnonymousResourceCollection
    {
        return InspectionResource::collection($this->inspections->listForVehicle($request->userId(), $vehicleId));
    }

    /** POST /vehicles/{vehicleId}/inspections */
    public function store(CreateInspectionRequest $request, string $vehicleId): JsonResponse
    {
        [$inspection, $next, $closedAlertIds] = $this->inspections->create($request->userId(), $vehicleId, $request->validated());

        // InspectionCreated: the inspection plus the next deadline (only when approved) and the alerts it closed.
        return response()->json([
            ...(new InspectionResource($inspection))->resolve($request),
            'nextDeadline' => $next === null ? null : (new DeadlineResource($next))->resolve($request),
            'closedAlertIds' => $closedAlertIds,
        ], 201);
    }

    /** GET /vehicles/{vehicleId}/inspections/{inspectionId} */
    public function show(UserIdRequest $request, string $vehicleId, string $inspectionId): InspectionResource
    {
        return new InspectionResource($this->inspections->find($request->userId(), $vehicleId, $inspectionId));
    }
}
