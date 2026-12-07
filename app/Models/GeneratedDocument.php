<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GeneratedDocument extends Model
{
    protected $fillable = [
        'code',
        'document_template_id',
        'template_name',
        'template_version',
        'document_type',
        'client_id',
        'operation_code',
        'generated_by_user_id',
        'format',
        'engine',
        'status',
        'storage_path',
        'variables_payload',
        'error_message',
    ];

    protected $casts = [
        'variables_payload' => 'array',
    ];

    public function template(): BelongsTo
    {
        return $this->belongsTo(DocumentTemplate::class, 'document_template_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function generatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'generated_by_user_id');
    }

    public function conversionLogs(): HasMany
    {
        return $this->hasMany(DocumentConversionLog::class);
    }
}
