<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentPromise extends Model
{
    use HasFactory;

    public const STATUS_PENDIENTE = 'pendiente';
    public const STATUS_VENCE_HOY = 'vence_hoy';
    public const STATUS_VENCIDA = 'vencida';
    public const STATUS_CUMPLIDA = 'cumplida';
    public const STATUS_PARCIAL = 'parcialmente_cumplida';
    public const STATUS_ANULADA = 'anulada';

    protected $table = 'payment_promises';

    protected $fillable = [
        'interaction_id',
        'client_id',
        'advisor_id',
        'portfolio_id',
        'promise_date',
        'amount',
        'status',
        'fulfilled_at',
        'fulfilled_amount',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'promise_date' => 'date',
            'amount' => 'decimal:2',
            'fulfilled_amount' => 'decimal:2',
            'fulfilled_at' => 'datetime',
        ];
    }

    public function interaction(): BelongsTo
    {
        return $this->belongsTo(Interaction::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function advisor(): BelongsTo
    {
        return $this->belongsTo(Advisor::class);
    }

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(Portfolio::class);
    }

    public function reconciliations(): HasMany
    {
        return $this->hasMany(PaymentReconciliation::class);
    }
}
