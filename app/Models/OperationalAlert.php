<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OperationalAlert extends Model
{
    use HasFactory;

    public const SEVERITY_INFO = 'info';
    public const SEVERITY_WARNING = 'warning';
    public const SEVERITY_DANGER = 'danger';

    protected $table = 'operational_alerts';

    protected $fillable = [
        'code',
        'title',
        'description',
        'severity',
        'category',
        'count',
        'target_route',
        'is_acknowledged',
        'acknowledged_at',
        'advisor_id',
        'portfolio_id',
        'is_demo',
    ];

    protected function casts(): array
    {
        return [
            'count' => 'integer',
            'is_acknowledged' => 'boolean',
            'acknowledged_at' => 'datetime',
        ];
    }

    public function advisor(): BelongsTo
    {
        return $this->belongsTo(Advisor::class);
    }

    public function portfolio(): BelongsTo
    {
        return $this->belongsTo(Portfolio::class);
    }
}
