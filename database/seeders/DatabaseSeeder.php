<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        if (app()->environment('production')) {
            // En producción solo se siembran catálogos base sin cuentas ni contraseñas compartidas.
            // Crear el primer administrador mediante: php artisan escall:create-admin
            $this->call([
                RoleSeeder::class,
                ContactCatalogSeeder::class,
            ]);

            return;
        }

        $this->call([
            RoleSeeder::class,
            ContactCatalogSeeder::class,
            AdvisorAndUserSeeder::class,
            PortfolioSeeder::class,
            OperationalDataSeeder::class,
        ]);
    }
}
