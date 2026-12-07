<?php

namespace App\Http\Controllers\Alerts;

use App\Http\Controllers\Controller;
use App\Http\Resources\Alerts\AlertResource;
use App\Services\AlertService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AlertController extends Controller
{
    public function __construct(private readonly AlertService $alerts) {}

    /** GET /alerts (the user id is set by the auth.jwt middleware) */
    public function index(Request $request): AnonymousResourceCollection
    {
        return AlertResource::collection($this->alerts->list($request->user()->id));
    }
}
