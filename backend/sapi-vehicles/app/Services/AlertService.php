<?php

namespace App\Services;

use App\Exceptions\ProblemException;
use App\Models\Alert;
use App\Models\Deadline;
use App\Models\Part;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Alerts. Only the system creates them (R9) and nothing here closes them: that is done by the operations that
 * solve them (maintenance, payment, inspection and the change of a part).
 */
class AlertService
{
    /**
     * Creates the alert of a part or of a deadline of the vehicle. targetKm, dueDate and title are the ones sent
     * by the microservice.
     *
     * 404 if the vehicle does not exist, or the part or the deadline of that type is not of the vehicle. 409 if
     * there is already an open alert for it (R1), the deadline is not pending, or the part has no such limit.
     *
     * @param  array{vehicleId: string, type: string, trigger: string, title: string, partId?: ?string, deadlineId?: ?string, targetKm?: int|string|null, dueDate?: ?string}  $data
     */
    public function create(array $data): Alert
    {
        $vehicle = Vehicle::query()->findOrFail($data['vehicleId']);

        try {
            return DB::transaction(function () use ($vehicle, $data) {
                $origin = $data['type'] === Alert::TYPE_MAINTENANCE
                    ? $this->partFor($vehicle, $data['partId'], $data['trigger'])
                    : $this->pendingDeadline($vehicle, $data['type'], $data['deadlineId']);

                if ($origin->alerts()->where('status', Alert::STATUS_OPEN)->exists()) {
                    throw $this->openAlertExists();
                }

                $alert = $vehicle->alerts()->create([
                    'type' => $data['type'],
                    'trigger' => $data['trigger'],
                    'title' => $data['title'],
                    'part_id' => $data['partId'] ?? null,
                    'deadline_id' => $data['deadlineId'] ?? null,
                    'due_date' => $data['dueDate'] ?? null,
                    'target_km' => $data['targetKm'] ?? null,
                ]);

                // refresh() brings the values set by the database (status).
                return $alert->refresh()->setRelation('vehicle', $vehicle);
            });
        } catch (UniqueConstraintViolationException) {
            // Two requests at the same time: the partial unique index (R1) stopped the second one.
            throw $this->openAlertExists();
        }
    }

    /**
     * Alerts that match all the filters given, newest first.
     *
     * @param  ?string  $userId  if given, only the alerts of the vehicles of this user
     * @param  array{vehicleId?: string, status?: string, type?: string}  $filters
     * @return Collection<int, Alert>
     */
    public function list(?string $userId, array $filters): Collection
    {
        return $this->visibleTo($userId)
            ->when(isset($filters['vehicleId']), fn (Builder $q) => $q->where('vehicle_id', $filters['vehicleId']))
            ->when(isset($filters['status']), fn (Builder $q) => $q->where('status', $filters['status']))
            ->when(isset($filters['type']), fn (Builder $q) => $q->where('type', $filters['type']))
            ->orderByDesc('created_at')
            // Two alerts of the same second: the ids are time ordered.
            ->orderByDesc('id')
            ->get();
    }

    /**
     * @param  ?string  $userId  if given, the alert must be of a vehicle of this user (otherwise 404)
     */
    public function find(string $alertId, ?string $userId = null): Alert
    {
        return $this->visibleTo($userId)->findOrFail($alertId);
    }

    /** @return Builder<Alert> */
    private function visibleTo(?string $userId): Builder
    {
        return Alert::query()
            // AlertResource needs the vehicle (userId and kmRemaining): one query for all of them.
            ->with('vehicle')
            ->when($userId !== null, fn (Builder $q) => $q->whereHas(
                'vehicle',
                fn (Builder $vehicle) => $vehicle->ownedBy($userId),
            ));
    }

    private function partFor(Vehicle $vehicle, string $partId, string $trigger): Part
    {
        $part = $vehicle->parts()->findOrFail($partId);

        if ($trigger === Alert::TRIGGER_KM && $part->interval_km === null) {
            throw $this->conflict('Esta peça não tem limite em km.');
        }
        if ($trigger === Alert::TRIGGER_DATE && $part->interval_months === null) {
            throw $this->conflict('Esta peça não tem limite em meses.');
        }

        return $part;
    }

    private function pendingDeadline(Vehicle $vehicle, string $type, string $deadlineId): Deadline
    {
        $deadline = $vehicle->deadlines()->where('type', $type)->findOrFail($deadlineId);

        if ($deadline->status !== Deadline::STATUS_PENDING) {
            throw $this->conflict('Este prazo já não está pendente.');
        }

        return $deadline;
    }

    private function openAlertExists(): ProblemException
    {
        return $this->conflict('Já existe um alerta aberto para esta peça ou prazo.');
    }

    private function conflict(string $detail): ProblemException
    {
        return new ProblemException(409, 'Conflito', $detail);
    }
}
