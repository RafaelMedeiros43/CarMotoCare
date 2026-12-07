<?php

namespace App\Http\Controllers\Costs;

use App\Http\Controllers\Controller;
use App\Http\Requests\Costs\PayExpenseRequest;
use App\Http\Resources\Costs\ExpenseResource;
use App\Services\VehicleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ExpenseController extends Controller
{
    public function __construct(private readonly VehicleService $vehicles) {}

    /** GET /vehicles/{vehicleId}/expenses (no filters on the server: the period is filtered in the browser) */
    public function index(Request $request, string $vehicleId): AnonymousResourceCollection
    {
        return ExpenseResource::collection(
            $this->vehicles->listExpenses($request->user()->id, $vehicleId)
        );
    }

    /** POST /vehicles/{vehicleId}/expenses (pay the IUC or the insurance) */
    public function store(PayExpenseRequest $request, string $vehicleId): JsonResponse
    {
        $expense = $this->vehicles->payExpense($request->user()->id, $vehicleId, $request->validated());

        return (new ExpenseResource($expense))->response()->setStatusCode(201);
    }
}
