<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\RegisterUserRequest;
use App\Http\Resources\Account\UserResource;
use App\Services\AccountService;
use Illuminate\Http\JsonResponse;

class UserController extends Controller
{
    public function __construct(private readonly AccountService $accounts) {}

    /** POST /users */
    public function store(RegisterUserRequest $request): JsonResponse
    {
        $user = $this->accounts->register($request->validated());

        return (new UserResource($user))->response()->setStatusCode(201);
    }
}
