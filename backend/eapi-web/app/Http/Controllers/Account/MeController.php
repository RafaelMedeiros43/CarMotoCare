<?php

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use App\Http\Requests\Account\UpdateMeRequest;
use App\Http\Resources\Account\UserResource;
use App\Services\AccountService;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function __construct(private readonly AccountService $accounts) {}

    /** GET /users/me */
    public function show(Request $request): UserResource
    {
        return new UserResource($this->accounts->me($request->user()->id));
    }

    /** PATCH /users/me */
    public function update(UpdateMeRequest $request): UserResource
    {
        return new UserResource(
            $this->accounts->updateMe($request->user()->id, $request->validated())
        );
    }
}
