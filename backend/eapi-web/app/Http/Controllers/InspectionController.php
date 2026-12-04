<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateInspectionRequest;
use App\Http\Resources\DeadlineResource;
use App\Http\Resources\InspectionResource;
use App\Services\InspectionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class InspectionController extends Controller
{
    public function __construct(private readonly InspectionService $inspections) {}

    /** GET /vehicles/{vehicleId}/inspections */
    public function index(Request $request, string $vehicleId): AnonymousResourceCollection
    {
        return InspectionResource::collection($this->inspections->list($this->userId($request), $vehicleId));
    }

    /** POST /vehicles/{vehicleId}/inspections */
    public function store(CreateInspectionRequest $request, string $vehicleId): JsonResponse
    {
        $created = $this->inspections->create($this->userId($request), $vehicleId, $request->validated());
        $next = $created['nextDeadline'] ?? null;

        // InspectionCreated: the inspection plus the next deadline (only when approved) and the alerts it closed.
        return response()->json([
            ...(new InspectionResource($created))->resolve($request),
            'nextDeadline' => $next === null ? null : (new DeadlineResource($next))->resolve($request),
            'closedAlertIds' => $created['closedAlertIds'] ?? [],
        ], 201);
    }

    /** GET /vehicles/{vehicleId}/inspections/{inspectionId} */
    public function show(Request $request, string $vehicleId, string $inspectionId): InspectionResource
    {
        return new InspectionResource($this->inspections->find($this->userId($request), $vehicleId, $inspectionId));
    }

    /** The user id set by the auth.jwt middleware: the only source of the user. */
    private function userId(Request $request): string
    {
        return $request->attributes->get('userId');
    }
}
