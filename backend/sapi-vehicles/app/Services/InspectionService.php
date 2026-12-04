<?php

namespace App\Services;

use App\Models\Alert;
use App\Models\Deadline;
use App\Models\Inspection;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Periodic inspections. R6: only an approved inspection has a validity, and it closes the alert of the INSPECAO
 * deadline. The inspection deadline is never paid (DeadlineService::pay refuses it): it closes here.
 */
class InspectionService
{
    /** Up to this age (in months, on the new validity date) a car is inspected every 2 years; after it, every year. */
    private const CAR_BIENNIAL_MAX_MONTHS = 8 * 12;

    /**
     * Inspections of a vehicle, most recent first.
     *
     * @param  ?string  $userId  if given, the vehicle must belong to this user (otherwise 404)
     * @return Collection<int, Inspection>
     */
    public function list(string $vehicleId, ?string $userId = null): Collection
    {
        return $this->findVehicle($vehicleId, $userId)
            ->inspections()
            ->with('deficiencies')
            ->orderByDesc('date')
            ->orderByDesc('created_at')
            ->orderBy('id')
            ->get();
    }

    public function find(string $vehicleId, string $inspectionId, ?string $userId = null): Inspection
    {
        return $this->findVehicle($vehicleId, $userId)
            ->inspections()
            ->with('deficiencies')
            ->findOrFail($inspectionId);
    }

    /**
     * Registers the inspection and its deficiencies, all in one transaction. The km comes from the vehicle.
     *
     * An approved inspection that is the most recent approved one closes the pending INSPECAO deadline (paid on the
     * inspection date, without amount: the amount is in the inspection), creates the next one with the new validity
     * and closes the open alert of the closed deadline. An older approved one, or a failed one, is only recorded.
     *
     * Returns the inspection, the next deadline (or null) and the ids of the closed alerts.
     *
     * @param  ?string  $userId  if given, the vehicle must belong to this user (otherwise 404)
     * @param  array{date: string, result: string, amount: int|float|string, deficiencies?: array<int, array{description: string, severity: string}>}  $data
     * @return array{0: Inspection, 1: ?Deadline, 2: array<int, string>}
     */
    public function create(string $vehicleId, ?string $userId, array $data): array
    {
        $this->findVehicle($vehicleId, $userId);

        return DB::transaction(function () use ($vehicleId, $data) {
            // The lock makes a second inspection of the same vehicle wait for this one, so both never see the same
            // pending deadline (R2).
            $vehicle = Vehicle::query()->lockForUpdate()->findOrFail($vehicleId);

            $approved = $data['result'] === 'APROVADA';
            $validUntil = $approved ? $this->validUntil($vehicle, $data['date']) : null;
            $isLatestApproved = $approved && ! $vehicle->inspections()
                ->where('result', 'APROVADA')
                ->where('date', '>', $data['date'])
                ->exists();

            $inspection = $vehicle->inspections()->create([
                'date' => $data['date'],
                'result' => $data['result'],
                'amount' => $data['amount'],
                'km' => $vehicle->km,
                'valid_until' => $validUntil,
            ]);
            $inspection->deficiencies()->createMany($data['deficiencies'] ?? []);

            $next = null;
            $closedAlertIds = [];
            if ($isLatestApproved) {
                $pending = $vehicle->deadlines()->where('type', 'INSPECAO')->where('status', 'PENDENTE')->first();

                if ($pending !== null) {
                    // Closed first: the next one would be a second pending deadline of the type (R2).
                    $pending->update(['status' => 'CONCLUIDO', 'paid_at' => $data['date']]);

                    // R1: at most one open alert per deadline.
                    $closedAlertIds = $pending->alerts()->where('status', 'ABERTO')->pluck('id')->all();
                    if ($closedAlertIds !== []) {
                        Alert::query()->whereIn('id', $closedAlertIds)->update(['status' => 'FECHADO', 'closed_at' => now()]);
                    }
                }

                $next = $vehicle->deadlines()->create([
                    'type' => 'INSPECAO',
                    'status' => 'PENDENTE',
                    'due_date' => $validUntil,
                ])->refresh();
            }

            return [$inspection->refresh()->load('deficiencies'), $next, $closedAlertIds];
        });
    }

    /**
     * Pending INSPECAO deadlines of every vehicle, nearest date first, with the vehicle (for the alerts microservice).
     *
     * @return Collection<int, Deadline>
     */
    public function listPending(?string $dueBefore): Collection
    {
        return Deadline::query()
            ->with('vehicle')
            ->where('type', 'INSPECAO')
            ->where('status', 'PENDENTE')
            ->when($dueBefore !== null, fn ($q) => $q->where('due_date', '<=', $dueBefore))
            ->orderBy('due_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * Validity of an approved inspection, counted from its date. A MOTO: 2 years. A CARRO: 2 years while it is at
     * most 8 years old on that new date, then 1 year. The age is counted in months, because firstRegistration
     * only has the year and the month (AAAA-MM). NoOverflow: 29 February becomes 28 February, not 1 March.
     */
    private function validUntil(Vehicle $vehicle, string $date): string
    {
        $inTwoYears = Carbon::parse($date)->addYearsNoOverflow(2);

        if ($vehicle->type === 'MOTO') {
            return $inTwoYears->toDateString();
        }

        [$year, $month] = array_map('intval', explode('-', $vehicle->first_registration));
        $ageInMonths = ($inTwoYears->year - $year) * 12 + ($inTwoYears->month - $month);

        if ($ageInMonths <= self::CAR_BIENNIAL_MAX_MONTHS) {
            return $inTwoYears->toDateString();
        }

        return Carbon::parse($date)->addYearNoOverflow()->toDateString();
    }

    private function findVehicle(string $vehicleId, ?string $userId): Vehicle
    {
        return Vehicle::query()->ownedBy($userId)->findOrFail($vehicleId);
    }
}
