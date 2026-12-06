<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateDeadlineRequest;
use App\Http\Requests\ListPendingDeadlinesRequest;
use App\Http\Requests\PayDeadlineRequest;
use App\Http\Requests\ShowVehicleRequest;
use App\Http\Resources\DeadlineResource;
use App\Services\DeadlineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class DeadlineController extends Controller
{
    public function __construct(private readonly DeadlineService $deadlines) {}

    /** GET /vehicles/{vehicleId}/deadlines */
    public function index(ShowVehicleRequest $request, string $vehicleId): AnonymousResourceCollection
    {
        return DeadlineResource::collection($this->deadlines->listForVehicle($request->userId(), $vehicleId));
    }

    /** POST /vehicles/{vehicleId}/deadlines */
    public function store(CreateDeadlineRequest $request, string $vehicleId): JsonResponse
    {
        $deadline = $this->deadlines->create($request->userId(), $vehicleId, $request->validated());

        return (new DeadlineResource($deadline))->response()->setStatusCode(201);
    }

    /** PATCH /vehicles/{vehicleId}/deadlines/{deadlineId} */
    public function pay(PayDeadlineRequest $request, string $vehicleId, string $deadlineId): JsonResponse
    {
        [$deadline, $next, $closedAlertIds] = $this->deadlines->pay($request->userId(), $vehicleId, $deadlineId, $request->validated());

        // DeadlinePaymentResult: the paid deadline, the next one and the alerts closed by the payment.
        return response()->json([
            'deadline' => (new DeadlineResource($deadline))->resolve($request),
            'nextDeadline' => (new DeadlineResource($next))->resolve($request),
            'closedAlertIds' => $closedAlertIds,
        ]);
    }

    /** GET /deadlines */
    public function pending(ListPendingDeadlinesRequest $request): AnonymousResourceCollection
    {
        return DeadlineResource::collection(
            $this->deadlines->listPending($request->validated('type'), $request->validated('dueBefore'))
        );
    }
}
