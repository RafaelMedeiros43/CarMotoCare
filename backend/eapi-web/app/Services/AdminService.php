<?php

namespace App\Services;

use App\Clients\SapiUsersClient;
use App\Clients\SapiVehiclesClient;

/**
 * Read-only views for administrators (GET /admin/...). The data lives in the SAPIs; this service only
 * asks for it. The admin acts on behalf of another user by sending that user's id in X-User-Id to the
 * sapi-vehicles, the same header the EAPI sends for the logged-in user on the normal routes.
 */
class AdminService
{
    public function __construct(
        private readonly SapiUsersClient $users,
        private readonly SapiVehiclesClient $vehicles,
    ) {}

    /**
     * @param  array{q?: ?string, role?: string, limit?: int|string, offset?: int|string}  $query
     * @return array{users: array<int, array<string, mixed>>, total: int}
     */
    public function listUsers(array $query): array
    {
        // A null filter (e.g. "?q=" sent empty) is the same as no filter.
        return $this->users->listUsers(array_filter($query, fn ($value) => $value !== null));
    }

    /**
     * 404 if the account does not exist.
     *
     * @return array<string, mixed>
     */
    public function getUser(string $userId): array
    {
        return $this->users->getUser($userId);
    }

    /**
     * The vehicles of one account. The account is read first, so an unknown id is a 404
     * and not an empty list.
     *
     * @param  array{type?: string, limit?: int|string, offset?: int|string}  $query
     * @return array{vehicles: array<int, array<string, mixed>>, total: int}
     */
    public function userVehicles(string $userId, array $query): array
    {
        $this->users->getUser($userId);

        return $this->vehicles->listVehicles($userId, $query);
    }

    /**
     * Totals for the admin dashboard. The sapi-users already sends the total of a filtered list in
     * X-Total-Count, so asking for one row is enough to count.
     *
     * @return array{users: array{total: int, admins: int}}
     */
    public function stats(): array
    {
        return [
            'users' => [
                'total' => $this->users->listUsers(['limit' => 1])['total'],
                'admins' => $this->users->listUsers(['limit' => 1, 'role' => JwtService::ROLE_ADMIN])['total'],
            ],
        ];
    }
}
