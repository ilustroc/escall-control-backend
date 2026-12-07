<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentConversionLog extends Model
{
    protected $fillable = [
        'generated_document_id',
        'provider',
        'status',
        'external_task_id',
        'duration_ms',
        'message',
    ];

    public function generatedDocument(): BelongsTo
    {
        return $this->belongsTo(GeneratedDocument::class);
    }
}
