<?php

namespace App\Services;

use App\Clients\SapiVehiclesClient;

/**
 * Periodic inspections of the logged-in user's vehicles. The data and the rules (validity, next deadline, R6)
 * live in the sapi-vehicles; this service only orchestrates. The user id always comes from the JWT.
 */
class InspectionService
{
    public function __construct(private readonly SapiVehiclesClient $vehicles) {}

    /** @return array<int, array<string, mixed>> */
    public function list(string $userId, string $vehicleId): array
    {
        return $this->vehicles->listInspections($userId, $vehicleId);
    }

    /** @return array<string, mixed> */
    public function find(string $userId, string $vehicleId, string $inspectionId): array
    {
        return $this->vehicles->getInspection($userId, $vehicleId, $inspectionId);
    }

    /**
     * Registers the inspection. The body is sent as it was validated (only the contract fields): the km comes from
     * the vehicle in the sapi-vehicles.
     *
     * @param  array<string, mixed>  $data  validated body
     * @return array<string, mixed> the inspection plus nextDeadline and closedAlertIds
     */
    public function create(string $userId, string $vehicleId, array $data): array
    {
        return $this->vehicles->createInspection($userId, $vehicleId, $data);
    }
}
