<?php

namespace App\Http\Controllers\Costs;

use App\Http\Controllers\Controller;
use App\Http\Requests\Costs\ChangeDueDateRequest;
use App\Http\Requests\Costs\CreateDeadlineRequest;
use App\Http\Requests\Costs\ListPendingDeadlinesRequest;
use App\Http\Requests\Costs\PayDeadlineRequest;
use App\Http\Requests\UserIdRequest;
use App\Http\Resources\Costs\DeadlineResource;
use App\Services\DeadlineService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class DeadlineController extends Controller
{
    public function __construct(private readonly DeadlineService $deadlines) {}

    /** GET /vehicles/{vehicleId}/deadlines */
    public function index(UserIdRequest $request, string $vehicleId): AnonymousResourceCollection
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

    /** PUT /vehicles/{vehicleId}/deadlines/{deadlineId}/due-date */
    public function changeDueDate(ChangeDueDateRequest $request, string $vehicleId, string $deadlineId): DeadlineResource
    {
        return new DeadlineResource(
            $this->deadlines->changeDueDate($request->userId(), $vehicleId, $deadlineId, $request->validated('dueDate'))
        );
    }

    /** GET /deadlines */
    public function pending(ListPendingDeadlinesRequest $request): AnonymousResourceCollection
    {
        return DeadlineResource::collection(
            $this->deadlines->listPending($request->validated('type'), $request->validated('dueBefore'))
        );
    }
}
