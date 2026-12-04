<?php

namespace App\Services;

use App\Clients\SapiVehiclesClient;

/**
 * Alerts of the logged-in user's vehicles, kept by the sapi-vehicles. The user id always comes from the JWT, so a
 * user only sees the alerts of their own vehicles. The user cannot create or close alerts (R9).
 */
class AlertService
{
    public function __construct(private readonly SapiVehiclesClient $vehicles) {}

    /** @return array<int, array<string, mixed>> */
    public function list(string $userId): array
    {
        return $this->vehicles->listAlerts($userId);
    }
}
