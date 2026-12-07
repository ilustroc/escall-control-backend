<?php

namespace Database\Seeders;

use App\Models\DocumentTemplate;
use App\Models\DocumentTemplateVariable;
use App\Models\DocumentTemplateVersion;
use App\Models\Role;
use App\Models\User;
use App\Models\UserNotification;
use App\Services\DatabaseGuard;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class IhmUniversitySeeder extends Seeder
{
    public function run(): void
    {
        DatabaseGuard::assertSafeDatabase();

        $adminRole = Role::where('name', Role::ADMIN)->first();
        $supervisorRole = Role::where('name', Role::SUPERVISOR)->first();
        $analystRole = Role::where('name', Role::ANALYST)->first();
        $advisorRole = Role::where('name', Role::ADVISOR)->first();

        $ihmPassword = Hash::make('EscallDemo2026!');

        $ihmUsers = [
            [
                'email' => 'admin@demo.test',
                'name' => 'Fernando Quiñones',
                'role_id' => $adminRole->id,
                'advisor_id' => null,
                'password' => $ihmPassword,
                'active' => true,
            ],
            [
                'email' => 'supervisor@demo.test',
                'name' => 'Andrea Mendoza',
                'role_id' => $supervisorRole->id,
                'advisor_id' => null,
                'password' => $ihmPassword,
                'active' => true,
            ],
            [
                'email' => 'analista@demo.test',
                'name' => 'Jorge Salazar',
                'role_id' => $analystRole->id,
                'advisor_id' => null,
                'password' => $ihmPassword,
                'active' => true,
            ],
            [
                'email' => 'asesor@demo.test',
                'name' => 'Carlos Ramírez',
                'role_id' => $advisorRole->id,
                'advisor_id' => 1,
                'password' => $ihmPassword,
                'active' => true,
            ],
        ];

        $adminUser = null;
        foreach ($ihmUsers as $u) {
            $user = User::updateOrCreate(['email' => $u['email']], $u);
            if ($u['email'] === 'admin@demo.test') {
                $adminUser = $user;
            }
        }

        // Plantillas documentales iniciales
        $templates = [
            [
                'code' => 'TPL-CONST-PAGO',
                'name' => 'Constancia Interna de Pago',
                'description' => 'Certifica el registro de un abono en ESCALL Control.',
                'document_type' => 'Constancia interna de pago',
                'file_name' => 'constancia_interna_pago_v1.2.docx',
                'current_version' => '1.2',
                'vars' => ['${cliente_nombre}', '${cliente_dni}', '${operacion}', '${cartera}', '${monto_pagado}', '${fecha_pago}', '${fecha_generacion}', '${usuario_generador}'],
            ],
            [
                'code' => 'TPL-FICHA-360',
                'name' => 'Ficha Integral del Cliente',
                'description' => 'Resumen consolidado de titular, cartera, operaciones y saldos.',
                'document_type' => 'Ficha integral del cliente',
                'file_name' => 'ficha_integral_cliente_v1.0.docx',
                'current_version' => '1.0',
                'vars' => ['${cliente_nombre}', '${cliente_dni}', '${cartera}', '${asesor}', '${saldo_pendiente}', '${fecha_generacion}'],
            ],
            [
                'code' => 'TPL-REP-EJEC',
                'name' => 'Reporte Ejecutivo de Cobranzas',
                'description' => 'Plantilla para informes periódicos de cartera, gestiones y promesas.',
                'document_type' => 'Reporte ejecutivo',
                'file_name' => 'reporte_ejecutivo_escall_v2.0.docx',
                'current_version' => '2.0',
                'vars' => ['${cartera}', '${asesor}', '${fecha_generacion}', '${usuario_generador}'],
            ],
        ];

        foreach ($templates as $t) {
            $tpl = DocumentTemplate::updateOrCreate(
                ['code' => $t['code']],
                [
                    'name' => $t['name'],
                    'description' => $t['description'],
                    'document_type' => $t['document_type'],
                    'file_name' => $t['file_name'],
                    'current_version' => $t['current_version'],
                    'active' => true,
                    'responsible_user_id' => $adminUser?->id,
                ]
            );

            DocumentTemplateVersion::firstOrCreate(
                ['document_template_id' => $tpl->id, 'version' => $t['current_version']],
                [
                    'file_name' => $t['file_name'],
                    'notes' => 'Versión inicial.',
                    'author_user_id' => $adminUser?->id,
                ]
            );

            foreach ($t['vars'] as $vk) {
                DocumentTemplateVariable::firstOrCreate(
                    ['document_template_id' => $tpl->id, 'variable_key' => $vk],
                    ['is_authorized' => true]
                );
            }
        }

        // Notificaciones iniciales para usuarios principales
        if ($adminUser) {
            UserNotification::firstOrCreate(
                ['user_id' => $adminUser->id, 'title' => 'Base de datos operativa inicializada'],
                [
                    'category' => 'sync',
                    'category_label' => 'Sistema',
                    'message' => 'ESCALL Control conectado correctamente a la base de datos local escall_control_ihm.',
                    'related_path' => '/centro-control',
                    'is_read' => false,
                ]
            );
        }
    }
}
