<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentReconciliation extends Model
{
    use HasFactory;

    protected $table = 'payment_reconciliations';

    protected $fillable = [
        'payment_id',
        'payment_promise_id',
        'reconciled_by_user_id',
        'reconciled_amount',
        'reconciled_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'reconciled_amount' => 'decimal:2',
            'reconciled_at' => 'datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function promise(): BelongsTo
    {
        return $this->belongsTo(PaymentPromise::class, 'payment_promise_id');
    }

    public function reconciledBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reconciled_by_user_id');
    }
}
