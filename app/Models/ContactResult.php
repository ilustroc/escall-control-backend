<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ContactResult extends Model
{
    use HasFactory;

    public const CANCELACION = 1;
    public const PAGO_PARCIAL = 2;
    public const CONVENIO_DE_PAGO = 3;
    public const PROMESA_DE_PAGO = 4;
    public const NEGOCIACION = 5;
    public const RECORDATORIO_DE_PAGO = 6;
    public const SEGUIMIENTO = 7;
    public const TITULAR_SOLICITA_VOLVER_A_LLAMAR = 8;
    public const RECLAMO = 9;
    public const ENCARGO_EN_DOMICILIO = 10;
    public const ILOCALIZADO = 11;
    public const NUMERO_EQUIVOCADO = 12;
    public const FALLECIDO = 13;
    public const BUZON_DE_VOZ = 14;
    public const NO_CONTESTA = 15;

    protected $table = 'contact_results';

    protected $fillable = [
        'id',
        'contact_group_id',
        'code',
        'name',
        'is_effective_contact',
        'generates_promise',
    ];

    protected function casts(): array
    {
        return [
            'is_effective_contact' => 'boolean',
            'generates_promise' => 'boolean',
        ];
    }

    public function group(): BelongsTo
    {
        return $this->belongsTo(ContactGroup::class, 'contact_group_id');
    }

    public function aliases(): HasMany
    {
        return $this->hasMany(ContactResultAlias::class);
    }

    public function interactions(): HasMany
    {
        return $this->hasMany(Interaction::class);
    }
}
