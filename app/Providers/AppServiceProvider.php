<?php

namespace App\Providers;

use App\Services\DatabaseGuard;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Events\ConnectionEstablished;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Guardia de solo lectura automático al establecer cualquier conexión read_only (production_readonly)
        Event::listen(ConnectionEstablished::class, function (ConnectionEstablished $event): void {
            DatabaseGuard::attachReadOnlyGuard($event->connection);
        });

        // Protección contra migraciones, seeders o wipes accidentales sobre bases protegidas
        Event::listen(CommandStarting::class, function (CommandStarting $event): void {
            $targetConn = null;
            if ($event->input->hasOption('database')) {
                $opt = $event->input->getOption('database');
                $targetConn = is_string($opt) && $opt !== '' ? $opt : null;
            }
            DatabaseGuard::assertMigrationAllowed($event->command, $targetConn);
        });
    }
}
