<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class FileImport extends Model
{
    use HasFactory;

    public const TYPE_ASSIGNMENTS = 'assignments';
    public const TYPE_PAYMENTS = 'payments';

    public const STATUS_PENDING = 'pending';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_OBSERVED = 'observed';
    public const STATUS_FAILED = 'failed';

    protected $table = 'file_imports';

    protected $fillable = [
        'file_type',
        'file_name',
        'file_hash',
        'period',
        'total_rows',
        'valid_rows',
        'observed_rows',
        'status',
        'imported_by_user_id',
        'error_message',
    ];

    protected function casts(): array
    {
        return [
            'total_rows' => 'integer',
            'valid_rows' => 'integer',
            'observed_rows' => 'integer',
        ];
    }

    public function importedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'imported_by_user_id');
    }

    public function observations(): HasMany
    {
        return $this->hasMany(FileImportObservation::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }
}
