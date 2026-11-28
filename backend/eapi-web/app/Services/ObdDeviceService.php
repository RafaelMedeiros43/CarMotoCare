<?php

namespace App\Services;

use App\Clients\SapiVehiclesClient;

/**
 * OBD device of the logged-in user's vehicles. The pairing is kept by the sapi-vehicles; the user id always
 * comes from the JWT, so a user only reaches their own vehicles.
 */
class ObdDeviceService
{
    public function __construct(private readonly SapiVehiclesClient $vehicles) {}

    /**
     * @param  array{deviceId: string, name?: ?string}  $data
     * @return array<string, mixed>
     */
    public function pair(string $userId, string $vehicleId, array $data): array
    {
        return $this->vehicles->pairObdDevice($userId, $vehicleId, $data);
    }

    /** @return array<string, mixed> */
    public function find(string $userId, string $vehicleId): array
    {
        return $this->vehicles->getObdDevice($userId, $vehicleId);
    }

    public function unpair(string $userId, string $vehicleId): void
    {
        $this->vehicles->unpairObdDevice($userId, $vehicleId);
    }
}
