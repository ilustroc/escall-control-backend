<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DocumentTemplateVariable extends Model
{
    protected $fillable = [
        'document_template_id',
        'variable_key',
        'label',
        'is_authorized',
    ];

    protected $casts = [
        'is_authorized' => 'boolean',
    ];

    public function template(): BelongsTo
    {
        return $this->belongsTo(DocumentTemplate::class, 'document_template_id');
    }
}
