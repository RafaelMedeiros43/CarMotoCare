<?php

namespace App\Services;

use App\Exceptions\ProblemException;
use App\Models\ObdDevice;
use App\Models\Vehicle;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Pairing of the OBD device (docs/api/sapi-vehicles.yaml, /vehicles/{vehicleId}/obd-device).
 * A vehicle has at most one device and a device is in at most one vehicle (obd_devices: device_id is the
 * primary key and vehicle_id is unique).
 */
class ObdDeviceService
{
    /**
     * Pairs the device with the vehicle, replacing the current one (PUT).
     * The same device again keeps pairedAt and lastReadingAt and only changes the name; another device
     * starts with new dates. The readings of the old device stay (obd_readings has no FK to it).
     *
     * @param  ?string  $userId  if given, the vehicle must belong to this user (otherwise 404)
     */
    public function pair(?string $userId, string $vehicleId, string $deviceId, ?string $name): ObdDevice
    {
        try {
            return DB::transaction(function () use ($vehicleId, $userId, $deviceId, $name) {
                // Not Vehicle::findFor: the lock makes two pairings of the same vehicle wait for each other.
                $vehicle = Vehicle::query()->ownedBy($userId)->lockForUpdate()->findOrFail($vehicleId);
                $current = $vehicle->obdDevice;

                if ($current?->device_id === $deviceId) {
                    $current->update(['name' => $name]);

                    return $current;
                }

                if (ObdDevice::query()->whereKey($deviceId)->exists()) {
                    throw $this->pairedElsewhere();
                }

                $current?->delete();

                return $vehicle->obdDevice()->create([
                    'device_id' => $deviceId,
                    'name' => $name,
                    // Set here and not by the column default, so the answer has the date without a new query.
                    'paired_at' => now(),
                    'last_reading_at' => null,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            // Another vehicle took the device between the check and the insert: the primary key stopped it.
            throw $this->pairedElsewhere();
        }
    }

    /**
     * The device paired with the vehicle (GET). 404 if the vehicle does not exist, belongs to another user
     * or has no device: the same answer, so the client cannot tell which of the three it was.
     *
     * @param  ?string  $userId  if given, the vehicle must belong to this user (otherwise 404)
     */
    public function find(?string $userId, string $vehicleId): ObdDevice
    {
        return Vehicle::findFor($userId, $vehicleId)->obdDevice()->firstOrFail();
    }

    /**
     * Unpairs the device of the vehicle (DELETE). The readings stay and the device becomes free for
     * another vehicle. 404 in the same cases as find.
     *
     * @param  ?string  $userId  if given, the vehicle must belong to this user (otherwise 404)
     */
    public function unpair(?string $userId, string $vehicleId): void
    {
        $this->find($userId, $vehicleId)->delete();
    }

    /**
     * A paired device with its vehicle loaded (GET /obd-devices/{deviceId}, for the OBD microservice; no
     * X-User-Id). 404 if the device is not paired with any vehicle.
     */
    public function lookup(string $deviceId): ObdDevice
    {
        return ObdDevice::query()->with('vehicle')->findOrFail($deviceId);
    }

    /** Says nothing about the other vehicle, which may belong to another user. */
    private function pairedElsewhere(): ProblemException
    {
        return new ProblemException(409, 'Conflito', 'Este dispositivo já está emparelhado com outro veículo.');
    }
}
