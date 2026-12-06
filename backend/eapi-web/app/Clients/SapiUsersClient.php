<?php

namespace App\Clients;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/**
 * HTTP client for the sapi-users System API (docs/api/sapi-users.yaml).
 *
 * Problem responses from the SAPI (400, 401, 404, 409) are rethrown as ProblemException with the
 * same status, title, detail and field errors, so the browser sees the SAPI's message.
 * Anything else (SAPI down, timeout, 5xx) becomes a 502.
 */
class SapiUsersClient extends SapiClient
{
    protected string $config = 'services.sapi_users.url';

    protected array $passthrough = [400, 401, 404, 409];

    protected string $unavailable = 'O serviço de utilizadores não está disponível. Tente novamente dentro de instantes.';

    /**
     * POST /users
     *
     * @param  array{name: string, email: string, password: string}  $data
     * @return array{id: string, name: string, email: string, role: string, createdAt: ?string}
     */
    public function createUser(array $data): array
    {
        return $this->send(fn (PendingRequest $http) => $http->post('/users', $data));
    }

    /**
     * POST /authentications
     *
     * @return array{userId: string, name: string, email: string, role: string}
     */
    public function verifyCredentials(string $email, string $password): array
    {
        return $this->send(fn (PendingRequest $http) => $http->post('/authentications', [
            'email' => $email,
            'password' => $password,
        ]));
    }

    /**
     * GET /users/{userId}
     *
     * @return array{id: string, name: string, email: string, role: string, createdAt: ?string}
     */
    public function getUser(string $userId): array
    {
        return $this->send(fn (PendingRequest $http) => $http->get('/users/'.rawurlencode($userId)));
    }

    /**
     * PATCH /users/{userId}
     *
     * @param  array{name?: string, email?: string, newPassword?: string, currentPassword?: string}  $data
     * @return array{id: string, name: string, email: string, role: string, createdAt: ?string}
     */
    public function updateUser(string $userId, array $data): array
    {
        return $this->send(fn (PendingRequest $http) => $http->patch('/users/'.rawurlencode($userId), $data));
    }

    /**
     * GET /users
     *
     * @param  array{q?: string, role?: string, limit?: int|string, offset?: int|string}  $query
     * @return array{users: array<int, array<string, mixed>>, total: int}
     */
    public function listUsers(array $query = []): array
    {
        $response = $this->request(fn (PendingRequest $http) => $http->get('/users', $query));
        $users = $response->json() ?? [];

        return [
            'users' => $users,
            'total' => (int) ($response->header('X-Total-Count') ?: count($users)),
        ];
    }

    /**
     * @param  callable(PendingRequest): Response  $call
     * @return array<string, mixed>
     */
    private function send(callable $call): array
    {
        return $this->request($call)->json() ?? [];
    }
}
