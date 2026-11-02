<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StagingInteraction extends Model
{
    use HasFactory;

    protected $table = 'staging_interactions';

    protected $fillable = [
        'sync_run_id',
        'managed_at_raw',
        'document_number_raw',
        'phone_raw',
        'contact_type_raw',
        'result_type_raw',
        'observation_raw',
        'commitment_date_raw',
        'commitment_amount_raw',
        'advisor_name_raw',
        'portfolio_code_raw',
        'raw_payload',
        'source_fingerprint',
        'status',
        'validation_errors',
    ];

    protected function casts(): array
    {
        return [
            'raw_payload' => 'array',
            'validation_errors' => 'array',
        ];
    }

    public function syncRun(): BelongsTo
    {
        return $this->belongsTo(SyncRun::class);
    }
}
