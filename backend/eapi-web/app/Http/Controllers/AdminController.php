<?php

namespace App\Http\Controllers;

use App\Http\Requests\ListUsersRequest;
use App\Http\Requests\ListVehiclesRequest;
use App\Http\Resources\UserResource;
use App\Http\Resources\VehicleResource;
use App\Services\AdminService;
use Illuminate\Http\JsonResponse;

/** GET /admin/...: every route is behind the "auth.jwt" and "admin" middleware. */
class AdminController extends Controller
{
    public function __construct(private readonly AdminService $admin) {}

    /** GET /admin/stats */
    public function stats(): JsonResponse
    {
        return response()->json($this->admin->stats());
    }

    /** GET /admin/users */
    public function users(ListUsersRequest $request): JsonResponse
    {
        $result = $this->admin->listUsers($request->validated());

        return UserResource::collection($result['users'])
            ->response()
            ->header('X-Total-Count', $result['total']);
    }

    /** GET /admin/users/{userId} */
    public function user(string $userId): UserResource
    {
        return new UserResource($this->admin->getUser($userId));
    }

    /** GET /admin/users/{userId}/vehicles */
    public function userVehicles(ListVehiclesRequest $request, string $userId): JsonResponse
    {
        $result = $this->admin->userVehicles($userId, $request->validated());

        return VehicleResource::collection($result['vehicles'])
            ->response()
            ->header('X-Total-Count', $result['total']);
    }
}
