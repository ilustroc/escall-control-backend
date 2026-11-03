<?php

namespace Database\Seeders;

use App\Models\Entity;
use App\Models\Portfolio;
use App\Models\PortfolioAlias;
use Illuminate\Database\Seeder;

class PortfolioSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $entities = [
            ['id' => 1, 'code' => 'BCP', 'name' => 'Banco de Crédito del Perú'],
            ['id' => 2, 'code' => 'BBVA', 'name' => 'BBVA Perú'],
            ['id' => 3, 'code' => 'IBK', 'name' => 'Banco Internacional del Perú - Interbank'],
        ];

        foreach ($entities as $e) {
            Entity::updateOrCreate(['id' => $e['id']], $e);
        }

        $portfolios = [
            ['id' => 1, 'entity_id' => 1, 'code' => 'CARTERA_A', 'name' => 'CARTERA A', 'type' => 'internal', 'description' => 'Consumo Castigo'],
            ['id' => 2, 'entity_id' => 2, 'code' => 'CARTERA_B', 'name' => 'CARTERA B', 'type' => 'internal', 'description' => 'Tarjetas de Crédito'],
            ['id' => 3, 'entity_id' => 3, 'code' => 'CARTERA_C', 'name' => 'CARTERA C', 'type' => 'internal', 'description' => 'Préstamos Personales'],
            ['id' => 8, 'entity_id' => 1, 'code' => 'TEC_CENTER', 'name' => 'TEC CENTER', 'type' => 'internal', 'description' => 'Cartera comercial operativa TEC CENTER'],
            ['id' => 9, 'entity_id' => 1, 'code' => 'KP_INVEST', 'name' => 'KP INVEST', 'type' => 'internal', 'description' => 'Cartera comercial operativa KP INVEST'],
        ];

        foreach ($portfolios as $p) {
            Portfolio::updateOrCreate(['id' => $p['id']], $p);
        }

        $aliases = [
            ['portfolio_id' => 1, 'alias_raw' => 'CARTERA A'],
            ['portfolio_id' => 1, 'alias_raw' => 'BCP CASTIGO'],
            ['portfolio_id' => 2, 'alias_raw' => 'CARTERA B'],
            ['portfolio_id' => 2, 'alias_raw' => 'BBVA TARJETAS'],
            ['portfolio_id' => 3, 'alias_raw' => 'CARTERA C'],
            ['portfolio_id' => 3, 'alias_raw' => 'INTERBANK PRESTAMOS'],
        ];

        foreach ($aliases as $a) {
            PortfolioAlias::firstOrCreate(
                [
                    'portfolio_id' => $a['portfolio_id'],
                    'alias_raw' => $a['alias_raw'],
                ],
                $a
            );
        }
    }
}
