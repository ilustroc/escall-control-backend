<?php

namespace Database\Seeders;

use App\Models\Advisor;
use App\Models\AdvisorAlias;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdvisorAndUserSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $advisorsData = [
            ['id' => 1, 'code' => 'ADV-001', 'name' => 'Juan Perez', 'normalized_name' => 'JUAN PEREZ', 'email' => 'juan.perez@escall.pe', 'portfolio_name' => 'CARTERA A'],
            ['id' => 2, 'code' => 'ADV-002', 'name' => 'Maria Rodriguez', 'normalized_name' => 'MARIA RODRIGUEZ', 'email' => 'maria.rodriguez@escall.pe', 'portfolio_name' => 'CARTERA B'],
            ['id' => 3, 'code' => 'ADV-003', 'name' => 'Carlos Mendoza', 'normalized_name' => 'CARLOS MENDOZA', 'email' => 'carlos.mendoza@escall.pe', 'portfolio_name' => 'CARTERA A'],
            ['id' => 4, 'code' => 'ADV-004', 'name' => 'Ana Gomez', 'normalized_name' => 'ANA GOMEZ', 'email' => 'ana.gomez@escall.pe', 'portfolio_name' => 'CARTERA C'],
            ['id' => 5, 'code' => 'ADV-005', 'name' => 'Luis Torres', 'normalized_name' => 'LUIS TORRES', 'email' => 'luis.torres@escall.pe', 'portfolio_name' => 'CARTERA B'],
            ['id' => 6, 'code' => 'ADV-006', 'name' => 'Sofia Vargas', 'normalized_name' => 'SOFIA VARGAS', 'email' => 'sofia.vargas@escall.pe', 'portfolio_name' => 'CARTERA A'],
            ['id' => 7, 'code' => 'ADV-007', 'name' => 'Diego Castillo', 'normalized_name' => 'DIEGO CASTILLO', 'email' => 'diego.castillo@escall.pe', 'portfolio_name' => 'CARTERA C'],
            ['id' => 8, 'code' => 'ADV-008', 'name' => 'Lucia Morales', 'normalized_name' => 'LUCIA MORALES', 'email' => 'lucia.morales@escall.pe', 'portfolio_name' => 'CARTERA B'],
            ['id' => 9, 'code' => 'ADV-009', 'name' => 'Jorge Herrera', 'normalized_name' => 'JORGE HERRERA', 'email' => 'jorge.herrera@escall.pe', 'portfolio_name' => 'CARTERA A'],
            ['id' => 10, 'code' => 'ADV-010', 'name' => 'Elena Ramos', 'normalized_name' => 'ELENA RAMOS', 'email' => 'elena.ramos@escall.pe', 'portfolio_name' => 'CARTERA C'],
        ];

        foreach ($advisorsData as $data) {
            $advisor = Advisor::updateOrCreate(['id' => $data['id']], $data);

            AdvisorAlias::firstOrCreate(
                [
                    'advisor_id' => $advisor->id,
                    'alias_raw' => mb_strtoupper($data['name']),
                ]
            );
        }

        $adminRole = Role::where('name', Role::ADMIN)->first();
        $supervisorRole = Role::where('name', Role::SUPERVISOR)->first();
        $analystRole = Role::where('name', Role::ANALYST)->first();
        $advisorRole = Role::where('name', Role::ADVISOR)->first();

        $defaultPassword = Hash::make('Demo2026*');

        $users = [
            [
                'email' => 'admin@escall.pe',
                'name' => 'Administrador General',
                'role_id' => $adminRole->id,
                'advisor_id' => null,
                'password' => $defaultPassword,
                'active' => true,
            ],
            [
                'email' => 'supervisor@escall.pe',
                'name' => 'Supervisor Cobranzas',
                'role_id' => $supervisorRole->id,
                'advisor_id' => null,
                'password' => $defaultPassword,
                'active' => true,
            ],
            [
                'email' => 'analista@escall.pe',
                'name' => 'Analista Control & BI',
                'role_id' => $analystRole->id,
                'advisor_id' => null,
                'password' => $defaultPassword,
                'active' => true,
            ],
            [
                'email' => 'asesor@escall.pe',
                'name' => 'Juan Perez',
                'role_id' => $advisorRole->id,
                'advisor_id' => 1,
                'password' => $defaultPassword,
                'active' => true,
            ],
        ];

        foreach ($users as $userData) {
            User::updateOrCreate(
                ['email' => $userData['email']],
                $userData
            );
        }
    }
}
