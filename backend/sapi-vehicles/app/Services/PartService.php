<?php

namespace App\Services;

use App\Exceptions\ProblemException;
use App\Models\Part;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Parts of the maintenance plan of a vehicle.
 */
class PartService
{
    /**
     * Parts in the order of the default plan (the order they were created in: the ids are time ordered).
     *
     * @param  ?string  $userId  if given, the vehicle must belong to this user (otherwise 404)
     * @return Collection<int, Part>
     */
    public function listForVehicle(string $vehicleId, ?string $userId = null): Collection
    {
        $vehicle = Vehicle::query()->ownedBy($userId)->findOrFail($vehicleId);

        $parts = $vehicle->parts()->orderBy('created_at')->orderBy('id')->get();

        // PartResource needs the km of the vehicle: hand it over to avoid one query per part.
        return $parts->each->setRelation('vehicle', $vehicle);
    }

    /**
     * Parts of every vehicle that match all the filters given, by vehicle and in the order of its plan.
     * Used by the maintenance and alerts microservice. The filtering is done by the database.
     *
     * @param  array{vehicleId?: string, kmRemainingLte?: int|string, dueWithinDays?: int|string, openAlert?: string}  $filters
     * @return Collection<int, Part>
     */
    public function filter(array $filters): Collection
    {
        $openAlert = fn (Builder $alerts) => $alerts->where('status', 'ABERTO');

        return Part::query()
            // Without this, the id and the dates of vehicles would overwrite the ones of the part.
            ->select('parts.*')
            ->join('vehicles', 'vehicles.id', '=', 'parts.vehicle_id')
            ->when(isset($filters['vehicleId']), fn (Builder $q) => $q->where('parts.vehicle_id', $filters['vehicleId']))
            ->when(
                isset($filters['kmRemainingLte']),
                fn (Builder $q) => $q->kmRemainingAtMost((int) $filters['kmRemainingLte']),
            )
            // "Today" comes from PHP, as in daysRemaining(), not from the clock of the database.
            ->when(
                isset($filters['dueWithinDays']),
                fn (Builder $q) => $q->nextDateAtMost(today()->addDays((int) $filters['dueWithinDays'])->toDateString()),
            )
            ->when(isset($filters['openAlert']), fn (Builder $q) => $filters['openAlert'] === 'true'
                ? $q->whereHas('alerts', $openAlert)
                : $q->whereDoesntHave('alerts', $openAlert))
            // PartResource needs the km of the vehicle: one query for all of them.
            ->with('vehicle')
            ->orderBy('parts.vehicle_id')
            ->orderBy('parts.created_at')
            ->orderBy('parts.id')
            ->get();
    }

    /**
     * Changes the interval and/or the reference (last service) of a part. No maintenance is created. If a value
     * really changes, the open alert of the part is closed (R9). The source becomes UTILIZADOR only when an interval
     * ends up different from the current one. A field missing from the data is not changed.
     *
     * @param  ?string  $userId  if given, the vehicle must belong to this user (otherwise 404)
     * @param  array{intervalKm?: ?int, intervalMonths?: ?int, lastServiceDate?: string, lastServiceKm?: int}  $data
     */
    public function update(string $vehicleId, string $partId, ?string $userId, array $data): Part
    {
        $vehicle = Vehicle::query()->ownedBy($userId)->findOrFail($vehicleId);
        $part = $vehicle->parts()->findOrFail($partId);

        $columns = [
            'intervalKm' => 'interval_km',
            'intervalMonths' => 'interval_months',
            'lastServiceDate' => 'last_service_date',
            'lastServiceKm' => 'last_service_km',
        ];
        foreach (array_intersect_key($columns, $data) as $field => $column) {
            $part->{$column} = $data[$field];
        }

        $errors = [];
        // Only a km that is being sent is checked: a stored one must not block a change of interval.
        if (isset($data['lastServiceKm']) && $data['lastServiceKm'] > $vehicle->km) {
            $errors[] = [
                'field' => 'lastServiceKm',
                'message' => "A quilometragem do último serviço não pode ser superior à atual do veículo ({$vehicle->km} km).",
            ];
        }
        if ($part->interval_km === null && $part->interval_months === null) {
            $errors[] = ['field' => 'body', 'message' => 'A peça tem de manter pelo menos um limite: em km ou em meses.'];
        }
        if ($errors !== []) {
            throw new ProblemException(400, 'Pedido inválido', 'Há campos inválidos.', $errors);
        }

        // isDirty compares after the casts, so "10000" over 10000 is not a change.
        $changed = $part->isDirty();
        if ($part->isDirty(['interval_km', 'interval_months'])) {
            $part->interval_source = 'UTILIZADOR';
        }

        DB::transaction(function () use ($part, $changed) {
            $part->save();

            // R9: the open alert was calculated with the old values. The alerts microservice creates a new one
            // if the part is still close to its service.
            if ($changed) {
                $part->alerts()->where('status', 'ABERTO')->update(['status' => 'FECHADO', 'closed_at' => now()]);
            }
        });

        return $part->setRelation('vehicle', $vehicle);
    }
}
