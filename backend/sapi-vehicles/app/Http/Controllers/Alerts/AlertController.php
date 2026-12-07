<?php

namespace App\Http\Controllers\Alerts;

use App\Http\Controllers\Controller;
use App\Http\Requests\Alerts\CreateAlertRequest;
use App\Http\Requests\Alerts\ListAlertsRequest;
use App\Http\Resources\Alerts\AlertResource;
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
}
