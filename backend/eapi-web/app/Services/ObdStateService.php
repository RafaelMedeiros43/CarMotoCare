<?php

namespace App\Services;

use App\Clients\SapiVehiclesClient;

/**
 * OBD state of the logged-in user's vehicles: the paired device and its most recent reading, kept by the
 * sapi-vehicles. The user id always comes from the JWT, so a user only reaches their own vehicles.
 */
class ObdStateService
{
    public function __construct(private readonly SapiVehiclesClient $vehicles) {}

    /** @return array<string, mixed> */
    public function find(string $userId, string $vehicleId): array
    {
        return $this->vehicles->getLatestReading($userId, $vehicleId);
    }
}
