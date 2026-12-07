<?php

namespace App\Http\Controllers\Costs;

use App\Http\Controllers\Controller;
use App\Http\Requests\Costs\CreateDeadlineRequest;
use App\Http\Resources\Costs\DeadlineResource;
use App\Services\VehicleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class DeadlineController extends Controller
{
    public function __construct(private readonly VehicleService $vehicles) {}

    /** GET /vehicles/{vehicleId}/deadlines */
    public function index(Request $request, string $vehicleId): AnonymousResourceCollection
    {
        return DeadlineResource::collection(
            $this->vehicles->listDeadlines($request->user()->id, $vehicleId)
        );
    }

    /** POST /vehicles/{vehicleId}/deadlines */
    public function store(CreateDeadlineRequest $request, string $vehicleId): JsonResponse
    {
        $deadline = $this->vehicles->createDeadline(
            $request->user()->id,
            $vehicleId,
            $request->validated(),
        );

        return (new DeadlineResource($deadline))->response()->setStatusCode(201);
    }
}
