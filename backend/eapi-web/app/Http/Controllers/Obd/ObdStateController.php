<?php

namespace App\Http\Controllers\Obd;

use App\Http\Controllers\Controller;
use App\Http\Resources\Obd\ObdStateResource;
use App\Services\ObdStateService;
use Illuminate\Http\Request;

class ObdStateController extends Controller
{
    public function __construct(private readonly ObdStateService $states) {}

    /** GET /vehicles/{vehicleId}/obd-state (the user id is set by the auth.jwt middleware) */
    public function show(Request $request, string $vehicleId): ObdStateResource
    {
        return new ObdStateResource($this->states->find($request->user()->id, $vehicleId));
    }
}
