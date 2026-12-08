<?php

namespace App\Services;

use App\Exceptions\ProblemException;
use App\Models\Alert;
use App\Models\Deadline;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Legal deadlines (IUC, SEGURO, INSPECAO) of a vehicle.
 * R2: a vehicle has at most one PENDENTE deadline per type.
 */
class DeadlineService
{
    /**
     * Deadlines of a vehicle: the pending ones first (nearest date first), then the paid ones (most recent first).
     *
     * @param  ?string  $userId  if given, the vehicle must belong to this user (otherwise 404)
     * @return Collection<int, Deadline>
     */
    public function listForVehicle(?string $userId, string $vehicleId): Collection
    {
        $vehicle = Vehicle::findFor($userId, $vehicleId);

        $pending = $vehicle->deadlines()->where('status', Deadline::STATUS_PENDING)->orderBy('due_date')->orderBy('id')->get();
        $paid = $vehicle->deadlines()->where('status', '<>', Deadline::STATUS_PENDING)->orderByDesc('due_date')->orderBy('id')->get();

        return $pending->concat($paid)->values();
    }

    /**
     * Creates the pending deadline of a type (409 if there is already one: R2).
     *
     * @param  array{type: string, dueDate: string}  $data
     */
    public function create(?string $userId, string $vehicleId, array $data): Deadline
    {
        $vehicle = Vehicle::findFor($userId, $vehicleId);

        try {
            return DB::transaction(function () use ($vehicle, $data) {
                $exists = $vehicle->deadlines()->where('type', $data['type'])->where('status', Deadline::STATUS_PENDING)->exists();
                if ($exists) {
                    throw $this->pendingExists();
                }

                return $vehicle->deadlines()->create([
                    'type' => $data['type'],
                    'status' => Deadline::STATUS_PENDING,
                    'due_date' => $data['dueDate'],
                ])->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            // Two requests at the same time: the partial unique index (R2) stopped the second one.
            throw $this->pendingExists();
        }
    }

    /**
     * Pays a pending IUC or SEGURO deadline (R5), all in one transaction: the deadline becomes CONCLUIDO, the next
     * one is created with the new validity and the open alert of the deadline is closed. The expense needs no row of
     * its own: the paid deadline is part of the expenses VIEW.
     *
     * Returns the paid deadline, the next one and the ids of the closed alerts.
     *
     * @param  ?string  $userId  if given, the vehicle must belong to this user (otherwise 404)
     * @param  array{amount: int|float|string, paidAt: string, validUntil: string, description?: ?string}  $data
     * @return array{0: Deadline, 1: Deadline, 2: array<int, string>}
     */
    public function pay(?string $userId, string $vehicleId, string $deadlineId, array $data): array
    {
        $vehicle = Vehicle::findFor($userId, $vehicleId);

        return DB::transaction(function () use ($vehicle, $deadlineId, $data) {
            // The lock makes a second payment of the same deadline wait, and then see it already paid (409).
            $deadline = $vehicle->deadlines()->lockForUpdate()->findOrFail($deadlineId);

            if ($deadline->status !== Deadline::STATUS_PENDING) {
                throw new ProblemException(409, 'Conflito', 'Este prazo já está pago.');
            }
            if ($deadline->type === Deadline::TYPE_INSPECTION) {
                throw new ProblemException(409, 'Conflito', 'O prazo da inspeção fecha ao registar a inspeção, não com um pagamento.');
            }

            // Paid first: the next one would be a second pending deadline of the type (R2).
            $closedAlertIds = $deadline->conclude([
                'paid_at' => $data['paidAt'],
                'amount' => $data['amount'],
                'description' => $data['description'] ?? null,
            ]);

            $next = $vehicle->deadlines()->create([
                'type' => $deadline->type,
                'status' => Deadline::STATUS_PENDING,
                'due_date' => $data['validUntil'],
            ])->refresh();

            return [$deadline->refresh(), $next, $closedAlertIds];
        });
    }

    /**
     * Corrects the due date of a pending deadline, without any payment. If the date changes, the open alert of the
     * deadline is closed: it was about the old date (the daily task of the ms-alerts creates a new one if needed).
     *
     * @param  ?string  $userId  if given, the vehicle must belong to this user (otherwise 404)
     */
    public function changeDueDate(?string $userId, string $vehicleId, string $deadlineId, string $dueDate): Deadline
    {
        $vehicle = Vehicle::findFor($userId, $vehicleId);

        return DB::transaction(function () use ($vehicle, $deadlineId, $dueDate) {
            // Same lock as in pay(): a payment at the same time waits, or is seen here (409).
            $deadline = $vehicle->deadlines()->lockForUpdate()->findOrFail($deadlineId);

            if ($deadline->status !== Deadline::STATUS_PENDING) {
                throw new ProblemException(409, 'Conflito', 'Só se pode mudar a data de um prazo pendente.');
            }

            if ($deadline->due_date->toDateString() !== $dueDate) {
                $deadline->update(['due_date' => $dueDate]);
                Alert::closeOpenAlertsOf('deadline_id', [$deadline->id]);
            }

            return $deadline->refresh();
        });
    }

    /**
     * Pending deadlines of every vehicle, nearest date first (for the alerts microservice).
     *
     * @return Collection<int, Deadline>
     */
    public function listPending(?string $type, ?string $dueBefore): Collection
    {
        return Deadline::query()
            ->where('status', Deadline::STATUS_PENDING)
            ->when($type !== null, fn ($q) => $q->where('type', $type))
            ->when($dueBefore !== null, fn ($q) => $q->where('due_date', '<=', $dueBefore))
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();
    }

    private function pendingExists(): ProblemException
    {
        return new ProblemException(409, 'Conflito', 'Já existe um prazo pendente deste tipo para este veículo.');
    }
}
