<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IntegrationCredential extends Model
{
    protected $fillable = [
        'integration_id',
        'credential_name',
        'encrypted_value',
        'updated_by',
    ];

    /**
     * Nunca serializar el valor cifrado ni descifrado en respuestas JSON o API Resources.
     */
    protected $hidden = [
        'encrypted_value',
    ];

    /**
     * Cifrado reversible nativo de Laravel (AES-256-CBC / APP_KEY).
     */
    protected $casts = [
        'encrypted_value' => 'encrypted',
    ];

    public function integration(): BelongsTo
    {
        return $this->belongsTo(IntegrationConfig::class, 'integration_id');
    }

    public function updatedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
