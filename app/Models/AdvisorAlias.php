<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AdvisorAlias extends Model
{
    use HasFactory;

    protected $table = 'advisor_aliases';

    protected $fillable = [
        'advisor_id',
        'alias_raw',
    ];

    public function advisor(): BelongsTo
    {
        return $this->belongsTo(Advisor::class);
    }
}
