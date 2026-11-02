<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ContactResultAlias extends Model
{
    use HasFactory;

    protected $table = 'contact_result_aliases';

    protected $fillable = [
        'contact_result_id',
        'alias_raw',
    ];

    public function result(): BelongsTo
    {
        return $this->belongsTo(ContactResult::class, 'contact_result_id');
    }
}
