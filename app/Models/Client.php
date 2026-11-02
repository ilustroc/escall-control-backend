<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Client extends Model
{
    use HasFactory;

    protected $table = 'clients';

    protected $fillable = [
        'document_type',
        'document_number',
        'full_name',
        'phone',
        'alt_phone',
        'email',
        'address',
        'city',
        'department',
    ];

    public function accounts(): HasMany
    {
        return $this->hasMany(ClientAccount::class);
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
