<?php

namespace App\Http\Controllers\Costs;

use App\Http\Controllers\Controller;
use App\Http\Requests\UserIdRequest;
use App\Http\Resources\Costs\ExpenseResource;
use App\Services\ExpenseService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ExpenseController extends Controller
{
    public function __construct(private readonly ExpenseService $expenses) {}

    /** GET /vehicles/{vehicleId}/expenses */
    public function index(UserIdRequest $request, string $vehicleId): AnonymousResourceCollection
    {
        return ExpenseResource::collection($this->expenses->listForVehicle($request->userId(), $vehicleId));
    }
}
