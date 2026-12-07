<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\CreateTokenRequest;
use App\Http\Resources\Account\TokenResource;
use App\Services\AccountService;
use Illuminate\Http\JsonResponse;

class TokenController extends Controller
{
    public function __construct(private readonly AccountService $accounts) {}

    /** POST /auth/tokens */
    public function store(CreateTokenRequest $request): JsonResponse
    {
        $data = $request->validated();

        return (new TokenResource($this->accounts->login($data['email'], $data['password'])))
            ->response()
            ->setStatusCode(201);
    }
}
