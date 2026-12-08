<?php

namespace App\Console\Commands;

use App\Models\Advisor;
use App\Models\Role;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class SeedAcademicUsersCommand extends Command
{
    protected $signature = 'escall:seed-academic-users {--dry-run : Simula sin crear registros}';

    protected $description = 'Crea el escenario académico independiente: 15 asesores sintéticos (5 KP INVEST, 5 TEC CENTER, 5 EXPERTIS), 3 supervisores y 1 administrador académico sin acceso a clientes reales.';

    private const PORTFOLIOS = [
        'KP INVEST' => [
            'prefix' => 'kp',
            'advisors' => [
                'Andrea Quispe Salazar',
                'Bruno Mendoza Paredes',
                'Camila Rojas Huamán',
                'Diego Vargas Luján',
                'Elena Castillo Ríos',
            ],
            'supervisor' => 'Supervisor Académico KP INVEST',
        ],
        'TEC CENTER' => [
            'prefix' => 'tec',
            'advisors' => [
                'Fernando León Chávez',
                'Gabriela Morales Vega',
                'Héctor Navarro Campos',
                'Isabel Torres Medina',
                'Javier Romero Silva',
            ],
            'supervisor' => 'Supervisor Académico TEC CENTER',
        ],
        'EXPERTIS' => [
            'prefix' => 'exp',
            'advisors' => [
                'Karla Gutiérrez Cruz',
                'Luis Flores Herrera',
                'Mariana Díaz Palacios',
                'Nicolás Cárdenas Soto',
                'Valeria Peña Delgado',
            ],
            'supervisor' => 'Supervisor Académico EXPERTIS',
        ],
    ];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');

        $adminRole = Role::where('name', Role::ADMIN)->first();
        $supRole = Role::where('name', Role::SUPERVISOR)->first();
        $advRole = Role::where('name', Role::ADVISOR)->first();

        if (! $adminRole || ! $supRole || ! $advRole) {
            $this->error('Los roles base no están inicializados. Ejecute RoleSeeder primero.');
            return self::FAILURE;
        }

        $created = 0;
        $updated = 0;
        $rows = [];

        // 1. Administrador académico
        $adminEmail = 'acad.admin@academico.escallperu.com';
        $adminPass = 'EscallAcad#Admin26!';
        if (! $dryRun) {
            $existed = User::where('email', $adminEmail)->exists();
            User::updateOrCreate(
                ['email' => $adminEmail],
                [
                    'name' => 'Administrador Académico ESCALL',
                    'password' => Hash::make($adminPass),
                    'role_id' => $adminRole->id,
                    'advisor_id' => null,
                    'active' => true,
                ]
            );
            $existed ? $updated++ : $created++;
        }
        $rows[] = ['Administrador', 'Todas (Académico)', $adminEmail, 'Individual segura'];

        // 2. Supervisores (3) y Asesores sintéticos (15) por cartera
        foreach (self::PORTFOLIOS as $portfolioName => $cfg) {
            $prefix = $cfg['prefix'];
            $supEmail = "acad.sup.{$prefix}@academico.escallperu.com";
            $supPass = 'EscallAcad#Sup' . ucfirst($prefix) . '26!';

            if (! $dryRun) {
                $existed = User::where('email', $supEmail)->exists();
                User::updateOrCreate(
                    ['email' => $supEmail],
                    [
                        'name' => $cfg['supervisor'],
                        'password' => Hash::make($supPass),
                        'role_id' => $supRole->id,
                        'advisor_id' => null,
                        'active' => true,
                    ]
                );
                $existed ? $updated++ : $created++;
            }
            $rows[] = ['Supervisor', $portfolioName, $supEmail, 'Individual segura'];

            foreach ($cfg['advisors'] as $idx => $advName) {
                $num = str_pad((string) ($idx + 1), 2, '0', STR_PAD_LEFT);
                $code = 'ACAD-' . strtoupper($prefix) . '-' . $num;
                $email = "acad.{$prefix}.{$num}@academico.escallperu.com";
                $pass = 'EscallAcad#' . ucfirst($prefix) . $num . '!';

                if (! $dryRun) {
                    $advisor = Advisor::updateOrCreate(
                        ['code' => $code],
                        [
                            'name' => $advName,
                            'normalized_name' => mb_strtoupper($advName),
                            'email' => $email,
                            'portfolio_name' => $portfolioName,
                            'active' => true,
                        ]
                    );

                    $existed = User::where('email', $email)->exists();
                    User::updateOrCreate(
                        ['email' => $email],
                        [
                            'name' => $advName,
                            'password' => Hash::make($pass),
                            'role_id' => $advRole->id,
                            'advisor_id' => $advisor->id,
                            'active' => true,
                        ]
                    );
                    $existed ? $updated++ : $created++;
                }

                $rows[] = ['Asesor', $portfolioName, $email, $code];
            }
        }

        $this->table(['Rol', 'Cartera', 'Correo académico', 'Código / Perfil'], $rows);
        $this->info(sprintf(
            '%s Escenario académico procesado: 19 cuentas (15 asesores, 3 supervisores, 1 admin). Creadas: %d | Actualizadas: %d.',
            $dryRun ? '[DRY-RUN]' : '[OK]',
            $created,
            $updated
        ));

        return self::SUCCESS;
    }
}
