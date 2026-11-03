<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClientAccount extends Model
{
    use HasFactory;

    protected $table = 'client_accounts';

    protected $fillable = [
        'client_id',
        'portfolio_id',
        'entity_id',
        'entity_name_raw',
        'account_number',
        'capital_amount',
        'interest_amount',
        'total_debt',
        'accumulated_payment',
        'currency',
        'debt_age_bucket',
        'status',
        'payment_status',
        'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'capital_amount' => 'decimal:2',
            'interest_amount' => 'decimal:2',
            'total_debt' => 'decimal:2',
            'accumulated_payment' => 'decimal:2',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(Portfolio::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(Assignment::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }
}
