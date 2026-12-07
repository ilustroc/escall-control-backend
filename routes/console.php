<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('escall:create-admin {--name=} {--email=}', function () {
    $name = $this->option('name') ?: $this->ask('Nombre completo del administrador');
    $email = $this->option('email') ?: $this->ask('Correo corporativo del administrador');
    $password = $this->secret('Contraseña segura (mínimo 12 caracteres)');

    if (! is_string($password) || mb_strlen($password) < 12) {
        $this->error('La contraseña debe tener al menos 12 caracteres.');

        return 1;
    }

    $role = Role::firstOrCreate(['name' => Role::ADMIN], ['description' => 'Administrador de sistema']);
    $user = User::updateOrCreate(
        ['email' => strtolower(trim((string) $email))],
        [
            'name' => trim((string) $name),
            'password' => Hash::make($password),
            'role_id' => $role->id,
            'active' => true,
        ]
    );

    $this->info("Administrador configurado correctamente: {$user->email}");

    return 0;
})->purpose('Crea o actualiza un administrador inicial en escarperu_control sin contraseñas predefinidas');

/*
|--------------------------------------------------------------------------
| Sincronización Automática con ESCALL.sp_gestiones (desactivada en producción)
|--------------------------------------------------------------------------
| En producción, Escall-Production es el único responsable de la ingesta de
| gestiones y llamadas. Mantener ESCALL_SYNC_SCHEDULER_ENABLED=false para
| evitar ejecuciones duplicadas de procedimientos almacenados.
*/
if (config('escall.sync_scheduler_enabled', false)) {
    Schedule::command('escall:sync-gestiones')
        ->everyFifteenMinutes()
        ->withoutOverlapping()
        ->runInBackground();
}
