<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UserNotificationPreference extends Model
{
    protected $fillable = [
        'user_id',
        'browser_enabled',
        'alerts_critical',
        'promises_due',
        'sync_errors',
        'imports_finished',
        'documents_ready',
    ];

    protected $casts = [
        'browser_enabled' => 'boolean',
        'alerts_critical' => 'boolean',
        'promises_due' => 'boolean',
        'sync_errors' => 'boolean',
        'imports_finished' => 'boolean',
        'documents_ready' => 'boolean',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
