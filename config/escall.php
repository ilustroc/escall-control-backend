<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Fuente de datos operativos de ESCALL Control
    |--------------------------------------------------------------------------
    | 'local'               : tablas operativas locales (entorno de pruebas / desarrollo)
    | 'production_readonly' : lectura exclusiva desde escarperu_production (cPanel)
    */
    'data_source' => env('ESCALL_DATA_SOURCE', 'local'),

    'production_readonly_connection' => env('ESCALL_PROD_RO_CONNECTION', 'production_readonly'),

    /*
    |--------------------------------------------------------------------------
    | Control de sincronización SP
    |--------------------------------------------------------------------------
    | En producción, Escall-Production es el único responsable de la ingesta SP.
    | Mantener en false para evitar ejecuciones duplicadas.
    */
    'sync_scheduler_enabled' => filter_var(env('ESCALL_SYNC_SCHEDULER_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Bloqueo de escrituras operativas y transferencia externa de PII
    |--------------------------------------------------------------------------
    | allow_operational_writes   : bloquea importaciones/conciliaciones sobre datos operativos en producción.
    | allow_external_pii_transfer: impide enviar datos personales/financieros reales a iLovePDF o Brevo
    |                              hasta contar con autorización empresarial expresa.
    */
    'allow_operational_writes' => filter_var(env('ESCALL_ALLOW_OPERATIONAL_WRITES', false), FILTER_VALIDATE_BOOLEAN),
    'allow_manual_interactions' => filter_var(env('ESCALL_ALLOW_MANUAL_INTERACTIONS', false), FILTER_VALIDATE_BOOLEAN),
    'allow_external_pii_transfer' => filter_var(env('ESCALL_ALLOW_EXTERNAL_PII_TRANSFER', false), FILTER_VALIDATE_BOOLEAN),

    /*
    |--------------------------------------------------------------------------
    | Protección DatabaseGuard
    |--------------------------------------------------------------------------
    */
    'blocked_databases' => env('ESCALL_BLOCKED_DATABASES', 'escarperu_production,escarperu_software,escall'),
    'allowed_databases' => env('ESCALL_ALLOWED_DATABASES', ''),
];
