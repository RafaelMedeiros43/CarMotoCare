<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * deadlines: prazos legais (IUC, SEGURO, INSPECAO).
 */
class Deadline extends Model
{
    use HasUuids;

    protected $fillable = [
        'vehicle_id',
        'type',
        'status',
        'due_date',
        'paid_at',
        'amount',
        'description',
    ];

    protected function casts(): array
    {
        return [
            'due_date' => 'date:Y-m-d',
            'paid_at' => 'date:Y-m-d',
            'amount' => 'decimal:2',
        ];
    }

    /**
     * Closes this pending deadline (CONCLUIDO) and its open alert (R1: at most one open alert per deadline).
     * Used by the payment of IUC and SEGURO and by an approved inspection. Returns the ids of the alerts closed.
     *
     * @param  array{paid_at: string, amount?: int|float|string, description?: ?string}  $payment
     * @return array<int, string>
     */
    public function conclude(array $payment): array
    {
        $this->update(['status' => 'CONCLUIDO'] + $payment);

        return Alert::closeOpenAlertsOf('deadline_id', [$this->id]);
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }

    public function alerts(): HasMany
    {
        return $this->hasMany(Alert::class);
    }
}
