<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PortfolioAlias extends Model
{
    use HasFactory;

    protected $table = 'portfolio_aliases';

    protected $fillable = [
        'portfolio_id',
        'alias_raw',
    ];

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(Portfolio::class);
    }
}
