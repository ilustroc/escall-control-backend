<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class IntegrationConfig extends Model
{
    protected $fillable = [
        'provider',
        'display_name',
        'category',
        'enabled',
        'configuration_source',
        'status',
        'settings',
        'last_checked_at',
        'last_success_at',
        'last_error_code',
        'created_by',
        'updated_by',
    ];

    protected $casts = [
        'enabled' => 'boolean',
        'settings' => 'array',
        'last_checked_at' => 'datetime',
        'last_success_at' => 'datetime',
    ];

    public function credentials(): HasMany
    {
        return $this->hasMany(IntegrationCredential::class, 'integration_id');
    }

    public function auditLogs(): HasMany
    {
        return $this->hasMany(IntegrationAuditLog::class, 'integration_id')->orderByDesc('created_at');
    }

    public function updatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
