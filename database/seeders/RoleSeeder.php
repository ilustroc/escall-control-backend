<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;

class RoleSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $roles = [
            [
                'id' => 1,
                'name' => Role::ADMIN,
                'display_name' => 'Administrador',
                'description' => 'Control total del sistema, configuración, importaciones, auditoría y reportes ejecutivos.',
            ],
            [
                'id' => 2,
                'name' => Role::SUPERVISOR,
                'display_name' => 'Supervisor',
                'description' => 'Monitoreo de equipo de cobranzas, asignaciones, alertas operativas y gestión de promesas.',
            ],
            [
                'id' => 3,
                'name' => Role::ANALYST,
                'display_name' => 'Analista',
                'description' => 'Carga y validación de archivos de asignaciones y pagos, calidad de datos y homologación.',
            ],
            [
                'id' => 4,
                'name' => Role::ADVISOR,
                'display_name' => 'Asesor',
                'description' => 'Vista operativa personal aislada a sus clientes asignados, gestiones, PDP y alertas.',
            ],
        ];

        foreach ($roles as $role) {
            Role::updateOrCreate(
                ['id' => $role['id']],
                $role
            );
        }
    }
}
