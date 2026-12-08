<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Interaction extends Model
{
    use HasFactory;

    protected $table = 'interactions';

    protected $fillable = [
        'sync_run_id',
        'source_fingerprint',
        'managed_at',
        'client_id',
        'client_account_id',
        'advisor_id',
        'created_by_user_id',
        'portfolio_id',
        'contact_result_id',
        'document_number',
        'phone',
        'channel',
        'duration_seconds',
        'observation',
        'contact_type_raw',
        'result_type_raw',
        'commitment_date_raw',
        'commitment_amount_raw',
        'next_call_at',
        'advisor_name_raw',
        'portfolio_code_raw',
        'source_system',
        'is_valid',
        'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'managed_at' => 'datetime',
            'commitment_date_raw' => 'date',
            'commitment_amount_raw' => 'decimal:6',
            'next_call_at' => 'datetime',
            'duration_seconds' => 'integer',
            'is_valid' => 'boolean',
            'is_demo' => 'boolean',
        ];
    }

    public function syncRun(): BelongsTo
    {
        return $this->belongsTo(SyncRun::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function clientAccount(): BelongsTo
    {
        return $this->belongsTo(ClientAccount::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function advisor(): BelongsTo
    {
        return $this->belongsTo(Advisor::class);
    }

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(Portfolio::class);
    }

    public function contactResult(): BelongsTo
    {
        return $this->belongsTo(ContactResult::class);
    }

    public function paymentPromise(): HasOne
    {
        return $this->hasOne(PaymentPromise::class);
    }
}
