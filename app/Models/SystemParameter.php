<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SystemParameter extends Model
{
    use HasFactory;

    protected $table = 'system_parameters';

    protected $fillable = [
        'key',
        'value',
        'type',
        'description',
    ];

    public static function get(string $key, mixed $default = null): mixed
    {
        $param = static::where('key', $key)->first();
        if (! $param) {
            return $default;
        }

        return match ($param->type) {
            'integer', 'int' => (int) $param->value,
            'float', 'double', 'decimal' => (float) $param->value,
            'boolean', 'bool' => filter_var($param->value, FILTER_VALIDATE_BOOLEAN),
            'json', 'array' => json_decode($param->value, true),
            default => $param->value,
        };
    }
}
