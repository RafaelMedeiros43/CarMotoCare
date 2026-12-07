<?php

namespace App\Http\Controllers\Workshops;

use App\Clients\SapiWorkshopsClient;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class WorkshopController extends Controller
{
    public function __construct(private readonly SapiWorkshopsClient $workshops) {}

    /** GET /workshops: the sapi-workshops validates the parameters and already answers in the contract's shape. */
    public function index(Request $request): JsonResponse
    {
        return response()->json($this->workshops->search($request->only(['lat', 'lon', 'radiusKm', 'type', 'q'])));
    }
}
