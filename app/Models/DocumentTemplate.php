<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class DocumentTemplate extends Model
{
    protected $fillable = [
        'code',
        'name',
        'description',
        'document_type',
        'file_name',
        'storage_path',
        'current_version',
        'active',
        'responsible_user_id',
    ];

    protected $casts = [
        'active' => 'boolean',
    ];

    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function versions(): HasMany
    {
        return $this->hasMany(DocumentTemplateVersion::class)->orderByDesc('created_at');
    }

    public function variables(): HasMany
    {
        return $this->hasMany(DocumentTemplateVariable::class);
    }
}
