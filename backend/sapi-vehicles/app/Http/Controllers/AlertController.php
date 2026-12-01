<?php

namespace App\Http\Controllers;

use App\Http\Requests\CreateAlertRequest;
use App\Http\Requests\ListAlertsRequest;
use App\Http\Requests\ShowVehicleRequest;
use App\Http\Resources\AlertResource;
use App\Services\AlertService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AlertController extends Controller
{
    public function __construct(private readonly AlertService $alerts) {}

    /** GET /alerts */
    public function index(ListAlertsRequest $request): AnonymousResourceCollection
    {
        return AlertResource::collection($this->alerts->list($request->userId(), $request->validated()));
    }

    /** POST /alerts */
    public function store(CreateAlertRequest $request): JsonResponse
    {
        $alert = $this->alerts->create($request->validated());

        return (new AlertResource($alert))->response()->setStatusCode(201);
    }

    /** GET /alerts/{alertId} */
    public function show(ShowVehicleRequest $request, string $alertId): AlertResource
    {
        return new AlertResource($this->alerts->find($alertId, $request->userId()));
    }
}
