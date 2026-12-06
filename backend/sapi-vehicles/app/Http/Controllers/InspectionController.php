<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateInspectionRequest;
use App\Http\Requests\ListPendingInspectionsRequest;
use App\Http\Requests\ShowVehicleRequest;
use App\Http\Resources\DeadlineResource;
use App\Http\Resources\InspectionResource;
use App\Http\Resources\PendingInspectionResource;
use App\Services\InspectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class InspectionController extends Controller
{
    public function __construct(private readonly InspectionService $inspections) {}

    /** GET /vehicles/{vehicleId}/inspections */
    public function index(ShowVehicleRequest $request, string $vehicleId): AnonymousResourceCollection
    {
        return InspectionResource::collection($this->inspections->list($request->userId(), $vehicleId));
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
    public function show(ShowVehicleRequest $request, string $vehicleId, string $inspectionId): InspectionResource
    {
        return new InspectionResource($this->inspections->find($request->userId(), $vehicleId, $inspectionId));
    }

    /** GET /inspections */
    public function pending(ListPendingInspectionsRequest $request): AnonymousResourceCollection
    {
        return PendingInspectionResource::collection($this->inspections->listPending($request->validated('dueBefore')));
    }
}
