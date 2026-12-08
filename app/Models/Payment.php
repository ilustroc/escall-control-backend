<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends Model
{
    use HasFactory;

    public const STATUS_UNMATCHED = 'unmatched';
    public const STATUS_MATCHED = 'matched';
    public const STATUS_AMBIGUOUS = 'ambiguous';

    protected $table = 'payments';

    protected $fillable = [
        'file_import_id',
        'client_id',
        'portfolio_id',
        'advisor_id',
        'client_account_id',
        'account_code_raw',
        'payment_date',
        'amount',
        'channel',
        'operation_number',
        'raw_operation_type',
        'advisor_name_raw',
        'reconciliation_status',
        'reconciled',
        'source_system',
        'simulation_key',
        'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'payment_date' => 'date',
            'amount' => 'decimal:2',
            'reconciled' => 'boolean',
        ];
    }

    public function fileImport(): BelongsTo
    {
        return $this->belongsTo(FileImport::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(Portfolio::class);
    }

    public function advisor(): BelongsTo
    {
        return $this->belongsTo(Advisor::class);
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(ClientAccount::class, 'client_account_id');
    }

    public function reconciliations(): HasMany
    {
        return $this->hasMany(PaymentReconciliation::class);
    }
}
