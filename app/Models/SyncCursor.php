<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class SyncCursor extends Model
{
    use HasFactory;

    protected $table = 'sync_cursors';

    protected $fillable = [
        'source_name',
        'last_successful_cursor',
        'last_run_at',
        'next_run_at',
        'status',
        'consecutive_failures',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'last_successful_cursor' => 'datetime',
            'last_run_at' => 'datetime',
            'next_run_at' => 'datetime',
            'consecutive_failures' => 'integer',
            'meta' => 'array',
        ];
    }

    public function runs(): HasMany
    {
        return $this->hasMany(SyncRun::class)->latest('id');
    }
}
