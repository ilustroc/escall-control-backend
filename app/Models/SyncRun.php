<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SyncRun extends Model
{
    use HasFactory;

    protected $table = 'sync_runs';

    protected $fillable = [
        'sync_cursor_id',
        'source_min_at',
        'source_max_at',
        'started_at',
        'finished_at',
        'fetched_count',
        'valid_count',
        'observed_count',
        'inserted_count',
        'duplicate_count',
        'status',
        'error_summary',
        'trigger',
    ];

    protected function casts(): array
    {
        return [
            'source_min_at' => 'datetime',
            'source_max_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'fetched_count' => 'integer',
            'valid_count' => 'integer',
            'observed_count' => 'integer',
            'inserted_count' => 'integer',
            'duplicate_count' => 'integer',
        ];
    }

    public function cursor(): BelongsTo
    {
        return $this->belongsTo(SyncCursor::class, 'sync_cursor_id');
    }

    public function stagingInteractions(): HasMany
    {
        return $this->hasMany(StagingInteraction::class);
    }

    public function interactions(): HasMany
    {
        return $this->hasMany(Interaction::class);
    }
}
