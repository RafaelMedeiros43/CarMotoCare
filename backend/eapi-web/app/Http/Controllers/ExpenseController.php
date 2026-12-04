<?php

namespace App\Http\Controllers;

use App\Http\Requests\PayExpenseRequest;
use App\Http\Resources\ExpenseResource;
use App\Services\MaintenanceService;
use App\Services\VehicleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ExpenseController extends Controller
{
    public function __construct(
        private readonly MaintenanceService $maintenances,
        private readonly VehicleService $vehicles,
    ) {}

    /** GET /vehicles/{vehicleId}/expenses (no filters on the server: the period is filtered in the browser) */
    public function index(Request $request, string $vehicleId): AnonymousResourceCollection
    {
        return ExpenseResource::collection(
            $this->maintenances->expenses($request->attributes->get('userId'), $vehicleId)
        );
    }

    /** POST /vehicles/{vehicleId}/expenses (pay the IUC or the insurance) */
    public function store(PayExpenseRequest $request, string $vehicleId): JsonResponse
    {
        $expense = $this->vehicles->payExpense($request->attributes->get('userId'), $vehicleId, $request->validated());

        return (new ExpenseResource($expense))->response()->setStatusCode(201);
    }
}
