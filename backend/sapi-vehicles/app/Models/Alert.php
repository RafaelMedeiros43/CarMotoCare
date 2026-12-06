<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * alerts. Origem é uma peça OU um prazo (R4). userId vem do veículo (junção, não se guarda).
 * Tem created_at e closed_at, mas não updated_at.
 */
class Alert extends Model
{
    use HasUuids;

    const UPDATED_AT = null;

    /** Valores de alerts.status (enum na base de dados). */
    public const STATUS_OPEN = 'ABERTO';

    public const STATUS_CLOSED = 'FECHADO';

    public const STATUSES = [self::STATUS_OPEN, self::STATUS_CLOSED];

    /** Valores de alerts.type: uma peça (MANUTENCAO) ou o tipo do prazo (R4). */
    public const TYPE_MAINTENANCE = 'MANUTENCAO';

    public const TYPES = [self::TYPE_MAINTENANCE, ...Deadline::TYPES];

    /** Valores de alerts.trigger. */
    public const TRIGGER_KM = 'KM';

    public const TRIGGER_DATE = 'DATA';

    public const TRIGGERS = [self::TRIGGER_KM, self::TRIGGER_DATE];

    protected $fillable = [
        'vehicle_id',
        'type',
        'trigger',
        'status',
        'title',
        'part_id',
        'deadline_id',
        'due_date',
        'target_km',
        'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date:Y-m-d',
            'target_km' => 'integer',
            'closed_at' => 'datetime',
        ];
    }

    /**
     * kmRemaining = target_km - km atual do veículo. Não se guarda (D6), porque mudaria a cada PUT /mileage.
     * Usa a relação vehicle: carregar com with('vehicle') nas listagens para evitar N+1.
     */
    protected function kmRemaining(): Attribute
    {
        return Attribute::get(fn () => $this->target_km === null
            ? null
            : $this->target_km - $this->vehicle->km);
    }

    /**
     * Closes the open alerts of the given parts or deadlines (R1: at most one open alert per part or deadline).
     * Returns the ids of the alerts closed.
     *
     * @param  'part_id'|'deadline_id'  $column
     * @param  array<int, string>  $partOrDeadlineIds
     * @return array<int, string>
     */
    public static function closeOpenAlertsOf(string $column, array $partOrDeadlineIds): array
    {
        if ($partOrDeadlineIds === []) {
            return [];
        }

        $ids = static::query()->whereIn($column, $partOrDeadlineIds)->where('status', self::STATUS_OPEN)->pluck('id')->all();

        if ($ids !== []) {
            static::query()->whereIn('id', $ids)->update(['status' => self::STATUS_CLOSED, 'closed_at' => now()]);
        }

        return $ids;
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function part(): BelongsTo
    {
        return $this->belongsTo(Part::class);
    }

    public function deadline(): BelongsTo
    {
        return $this->belongsTo(Deadline::class);
    }
}
