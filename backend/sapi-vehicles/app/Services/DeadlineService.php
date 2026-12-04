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
    public function listForVehicle(string $vehicleId, ?string $userId = null): Collection
    {
        $vehicle = $this->findVehicle($vehicleId, $userId);

        $pending = $vehicle->deadlines()->where('status', 'PENDENTE')->orderBy('due_date')->orderBy('id')->get();
        $paid = $vehicle->deadlines()->where('status', '<>', 'PENDENTE')->orderByDesc('due_date')->orderBy('id')->get();

        return $pending->concat($paid)->values();
    }

    /**
     * Creates the pending deadline of a type (409 if there is already one: R2).
     *
     * @param  array{type: string, dueDate: string}  $data
     */
    public function create(string $vehicleId, ?string $userId, array $data): Deadline
    {
        $vehicle = $this->findVehicle($vehicleId, $userId);

        try {
            return DB::transaction(function () use ($vehicle, $data) {
                $exists = $vehicle->deadlines()->where('type', $data['type'])->where('status', 'PENDENTE')->exists();
                if ($exists) {
                    throw $this->pendingExists();
                }

                return $vehicle->deadlines()->create([
                    'type' => $data['type'],
                    'status' => 'PENDENTE',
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
    public function pay(string $vehicleId, string $deadlineId, ?string $userId, array $data): array
    {
        $vehicle = $this->findVehicle($vehicleId, $userId);

        return DB::transaction(function () use ($vehicle, $deadlineId, $data) {
            // The lock makes a second payment of the same deadline wait, and then see it already paid (409).
            $deadline = $vehicle->deadlines()->lockForUpdate()->findOrFail($deadlineId);

            if ($deadline->status !== 'PENDENTE') {
                throw new ProblemException(409, 'Conflito', 'Este prazo já está pago.');
            }
            if ($deadline->type === 'INSPECAO') {
                throw new ProblemException(409, 'Conflito', 'O prazo da inspeção fecha ao registar a inspeção, não com um pagamento.');
            }

            // Paid first: the next one would be a second pending deadline of the type (R2).
            $deadline->update([
                'status' => 'CONCLUIDO',
                'paid_at' => $data['paidAt'],
                'amount' => $data['amount'],
                'description' => $data['description'] ?? null,
            ]);

            $next = $vehicle->deadlines()->create([
                'type' => $deadline->type,
                'status' => 'PENDENTE',
                'due_date' => $data['validUntil'],
            ])->refresh();

            // R1: at most one open alert per deadline.
            $closedAlertIds = $deadline->alerts()->where('status', 'ABERTO')->pluck('id')->all();
            if ($closedAlertIds !== []) {
                Alert::query()->whereIn('id', $closedAlertIds)->update(['status' => 'FECHADO', 'closed_at' => now()]);
            }

            return [$deadline->refresh(), $next, $closedAlertIds];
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
            ->where('status', 'PENDENTE')
            ->when($type !== null, fn ($q) => $q->where('type', $type))
            ->when($dueBefore !== null, fn ($q) => $q->where('due_date', '<=', $dueBefore))
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();
    }

    private function findVehicle(string $vehicleId, ?string $userId): Vehicle
    {
        return Vehicle::query()
            ->when($userId !== null, fn ($q) => $q->where('user_id', $userId))
            ->findOrFail($vehicleId);
    }

    private function pendingExists(): ProblemException
    {
        return new ProblemException(409, 'Conflito', 'Já existe um prazo pendente deste tipo para este veículo.');
    }
}
