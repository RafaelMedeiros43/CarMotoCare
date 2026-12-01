<?php

namespace App\Http\Controllers;

use App\Http\Resources\AlertResource;
use App\Services\AlertService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class AlertController extends Controller
{
    public function __construct(private readonly AlertService $alerts) {}

    /** GET /alerts (the user id is set by the auth.jwt middleware) */
    public function index(Request $request): AnonymousResourceCollection
    {
        return AlertResource::collection($this->alerts->list($request->attributes->get('userId')));
    }
}
