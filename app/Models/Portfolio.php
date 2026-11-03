<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Portfolio extends Model
{
    use HasFactory;

    protected $table = 'portfolios';

    protected $fillable = [
        'id',
        'entity_id',
        'code',
        'name',
        'description',
        'type',
        'internal_portfolio_id',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }

    public function internalPortfolio(): BelongsTo
    {
        return $this->belongsTo(Portfolio::class, 'internal_portfolio_id');
    }

    public function crmSourcePortfolios(): HasMany
    {
        return $this->hasMany(Portfolio::class, 'internal_portfolio_id');
    }

    public function scopeInternal($query)
    {
        return $query->where('type', 'internal');
    }

    public function scopeCrmSource($query)
    {
        return $query->where('type', 'crm_source');
    }

    public function entity(): BelongsTo
    {
        return $this->belongsTo(Entity::class);
    }

    public function aliases(): HasMany
    {
        return $this->hasMany(PortfolioAlias::class);
    }

    public function clientAccounts(): HasMany
    {
        return $this->hasMany(ClientAccount::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(Assignment::class);
    }

    public function interactions(): HasMany
    {
        return $this->hasMany(Interaction::class);
    }

    public function paymentPromises(): HasMany
    {
        return $this->hasMany(PaymentPromise::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }
}
