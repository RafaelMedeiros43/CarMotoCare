<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * parts. nextKm, kmRemaining, nextDate e daysRemaining calculam-se (D6).
 */
class Part extends Model
{
    use HasUuids;

    /** interval_source quando o utilizador muda o intervalo (o outro valor, CATALOGO, é o da base de dados por defeito). */
    public const SOURCE_USER = 'UTILIZADOR';

    protected $fillable = [
        'vehicle_id',
        'name',
        'interval_km',
        'interval_months',
        'interval_source',
        'last_service_km',
        'last_service_date',
    ];

    protected function casts(): array
    {
        return [
            'interval_km' => 'integer',
            'interval_months' => 'integer',
            'last_service_km' => 'integer',
            'last_service_date' => 'date:Y-m-d',
        ];
    }

    /** Km of the next service (docs/data/data-model.md, section 4). Null without a km interval. */
    public function nextKm(): ?int
    {
        return $this->interval_km === null ? null : $this->last_service_km + $this->interval_km;
    }

    /**
     * Km left until the next service, negative when overdue. Null without a km interval.
     * The km of the vehicle is a parameter so this never runs a query per part.
     */
    public function kmRemaining(int $vehicleKm): ?int
    {
        $nextKm = $this->nextKm();

        return $nextKm === null ? null : $nextKm - $vehicleKm;
    }

    /** Date of the next service (31 Jan + 1 month = 28 Feb). Null without a months interval. */
    public function nextDate(): ?CarbonInterface
    {
        return $this->interval_months === null
            ? null
            : $this->last_service_date->copy()->addMonthsNoOverflow($this->interval_months);
    }

    /** Days from today until the next date, negative when overdue. Null without a months interval. */
    public function daysRemaining(): ?int
    {
        $nextDate = $this->nextDate();

        return $nextDate === null ? null : (int) today()->diffInDays($nextDate, false);
    }

    /**
     * Parts with kmRemaining() up to this value, in SQL (GET /parts). The query needs the join with vehicles.
     * Without a km interval the sum is NULL, so the part is left out. bigint: the sum can pass the INTEGER limit.
     */
    public function scopeKmRemainingAtMost(Builder $query, int $km): void
    {
        $query->whereRaw('parts.last_service_km::bigint + parts.interval_km - vehicles.km <= ?', [$km]);
    }

    /**
     * Parts with nextDate() up to this date (YYYY-MM-DD), in SQL (GET /parts). Like addMonthsNoOverflow,
     * PostgreSQL gives 31 Jan + 1 month = 28 Feb. Without a months interval the part is left out.
     */
    public function scopeNextDateAtMost(Builder $query, string $date): void
    {
        $query->whereRaw(
            '(parts.last_service_date + make_interval(months => parts.interval_months))::date <= ?',
            [$date],
        );
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function maintenances(): BelongsToMany
    {
        return $this->belongsToMany(Maintenance::class, 'maintenance_parts')
            ->using(MaintenancePart::class)
            ->withPivot('cost');
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class);
    }
}
