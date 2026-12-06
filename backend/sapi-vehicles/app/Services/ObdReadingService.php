<?php

namespace App\Services;

use App\Models\ObdDevice;
use App\Models\ObdReading;
use App\Models\Vehicle;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Readings of the OBD device (docs/api/sapi-vehicles.yaml, /vehicles/{vehicleId}/readings), saved by the OBD
 * microservice. The state (ObdState) is the device paired now with its most recent reading.
 * A reading never changes the km of the vehicle: that is PUT /mileage (docs/mqtt/mqtt-contract.md, §3, step 2).
 */
class ObdReadingService
{
    /**
     * Saves a reading of the vehicle (POST). It is saved even if it is not from the paired device (it may have
     * been unpaired after the microservice looked it up) or if it repeats another one (QoS 1).
     * If it is from the paired device, it moves its lastReadingAt forward, never back.
     *
     * @param  array<string, mixed>  $data  validated by CreateReadingRequest (km, oilTemp and gps may be absent)
     * @param  ?string  $userId  if given, the vehicle must belong to this user (otherwise 404)
     */
    public function store(string $vehicleId, ?string $userId, array $data): ObdReading
    {
        return DB::transaction(function () use ($vehicleId, $userId, $data) {
            $vehicle = Vehicle::findFor($vehicleId, $userId);
            // In UTC because Eloquent sends the date to the database without the offset (Y-m-d H:i:s).
            $readAt = Carbon::parse($data['readAt'])->utc();

            $reading = $vehicle->obdReadings()->create([
                'device_id' => $data['deviceId'],
                'read_at' => $readAt,
                'km' => $data['km'] ?? null,
                'oil_temp' => $data['oilTemp'] ?? null,
                'latitude' => $data['gps']['latitude'] ?? null,
                'longitude' => $data['gps']['longitude'] ?? null,
            ]);

            // One conditional UPDATE: only the device paired with this vehicle, and only if the reading is newer.
            // No lock is needed, because the database compares the dates when it writes.
            ObdDevice::query()
                ->whereKey($data['deviceId'])
                ->where('vehicle_id', $vehicle->id)
                ->where(fn ($q) => $q->whereNull('last_reading_at')->orWhere('last_reading_at', '<', $readAt))
                ->update(['last_reading_at' => $readAt]);

            return $reading;
        });
    }

    /**
     * The OBD state of the vehicle (GET /readings/latest): the paired device and its most recent reading in this
     * vehicle, by readAt. Without a device, or without readings of it, the answer is an unsaved reading with only
     * vehicle_id and device_id, so the same Resource serves both cases. Readings of earlier devices do not count.
     *
     * @param  ?string  $userId  if given, the vehicle must belong to this user (otherwise 404)
     */
    public function latest(string $vehicleId, ?string $userId): ObdReading
    {
        // Not Vehicle::findFor: it also loads the paired device in the same query.
        $vehicle = Vehicle::query()->ownedBy($userId)->with('obdDevice')->findOrFail($vehicleId);
        $deviceId = $vehicle->obdDevice?->device_id;

        // Uses the index obd_readings (vehicle_id, read_at DESC).
        $reading = $deviceId === null ? null : $vehicle->obdReadings()
            ->where('device_id', $deviceId)
            ->orderByDesc('read_at')
            ->first();

        return $reading ?? new ObdReading(['vehicle_id' => $vehicle->id, 'device_id' => $deviceId]);
    }
}
