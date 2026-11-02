<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
|--------------------------------------------------------------------------
| Sincronización Automática con ESCALL.sp_gestiones
|--------------------------------------------------------------------------
| Se ejecuta cada 15 minutos en background con solapamiento controlado de 5 min.
| Bloqueo 'withoutOverlapping' para prevenir carreras o bloqueos mutuos.
*/
Schedule::command('escall:sync-gestiones')
    ->everyFifteenMinutes()
    ->withoutOverlapping()
    ->runInBackground();

