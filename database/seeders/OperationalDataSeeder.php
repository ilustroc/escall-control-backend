<?php

namespace Database\Seeders;

use App\Models\Advisor;
use App\Models\Assignment;
use App\Models\AssignmentPeriod;
use App\Models\Client;
use App\Models\ClientAccount;
use App\Models\ContactResult;
use App\Models\FileImport;
use App\Models\Interaction;
use App\Models\OperationalAlert;
use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\PaymentReconciliation;
use App\Models\Portfolio;
use App\Models\SyncCursor;
use App\Models\SyncRun;
use App\Models\SystemParameter;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

class OperationalDataSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Fecha determinística dentro del periodo 202611 para reproducibilidad de fixtures y pruebas
        $now = Carbon::create(2026, 11, 15, 12, 0, 0, 'America/Lima');
        $today = $now->toDateString();

        // 1. Periodo de asignación
        $period = AssignmentPeriod::updateOrCreate(
            ['code' => '202611'],
            [
                'name' => 'Noviembre 2026',
                'start_date' => '2026-11-01',
                'end_date' => '2026-11-30',
                'is_active' => true,
            ]
        );

        // 2. Cursor de sincronización inicial
        $cursor = SyncCursor::updateOrCreate(
            ['source_name' => 'sp_gestiones'],
            [
                'last_successful_cursor' => $now->copy()->subMinutes(15),
                'last_run_at' => $now->copy()->subMinutes(15),
                'next_run_at' => $now->copy(),
                'status' => 'idle',
                'consecutive_failures' => 0,
                'meta' => [
                    'cadence_minutes' => 15,
                    'overlap_minutes' => 5,
                    'procedure' => 'ESCALL.sp_gestiones',
                ],
            ]
        );

        // 3. Ejecución de sincronización representativa
        $syncRun = SyncRun::create([
            'sync_cursor_id' => $cursor->id,
            'source_min_at' => $now->copy()->subMinutes(30),
            'source_max_at' => $now->copy()->subMinutes(15),
            'started_at' => $now->copy()->subMinutes(15),
            'finished_at' => $now->copy()->subMinutes(14)->addSeconds(45),
            'fetched_count' => 12,
            'valid_count' => 12,
            'observed_count' => 0,
            'inserted_count' => 12,
            'duplicate_count' => 0,
            'status' => 'success',
            'error_summary' => null,
            'trigger' => 'scheduled',
        ]);

        // 4. Parámetros del sistema
        $parameters = [
            ['key' => 'sync.frequency_minutes', 'value' => '15', 'type' => 'integer', 'description' => 'Cadencia periódica del extractor de SP'],
            ['key' => 'sync.overlap_minutes', 'value' => '5', 'type' => 'integer', 'description' => 'Solapamiento de ventana incremental para mitigar demoras'],
            ['key' => 'company.name', 'value' => 'ESCALL Perú', 'type' => 'string', 'description' => 'Razón social corporativa'],
            ['key' => 'company.timezone', 'value' => 'America/Lima', 'type' => 'string', 'description' => 'Zona horaria operativa oficial'],
            ['key' => 'pdp.auto_reconcile_tolerance_days', 'value' => '3', 'type' => 'integer', 'description' => 'Margen de días para emparejar pago contra promesa'],
        ];

        foreach ($parameters as $param) {
            SystemParameter::updateOrCreate(['key' => $param['key']], $param);
        }

        // 5. Clientes demostrativos y asignación de cuentas
        $sampleClients = [
            [
                'document_type' => 'DNI',
                'document_number' => '45892104',
                'full_name' => 'CARLOS ALBERTO RAMIREZ SALAS',
                'email' => 'carlos.ramirez@example.com',
                'phone' => '987654321',
                'alt_phone' => '912345678',
                'department' => 'LIMA',
                'portfolio_id' => 1,
                'advisor_id' => 1, // Juan Perez
                'debt' => 4500.00,
                'account_number' => 'ACC-BCP-1001',
            ],
            [
                'document_type' => 'DNI',
                'document_number' => '71239845',
                'full_name' => 'ANA PATRICIA VEGA RUIZ',
                'email' => 'ana.vega@example.com',
                'phone' => '976543210',
                'alt_phone' => '998877665',
                'department' => 'AREQUIPA',
                'portfolio_id' => 1,
                'advisor_id' => 1, // Juan Perez
                'debt' => 2800.50,
                'account_number' => 'ACC-BCP-1002',
            ],
            [
                'document_type' => 'DNI',
                'document_number' => '10293847',
                'full_name' => 'MIGUEL ANGEL CASTRO CORTEZ',
                'email' => 'miguel.castro@example.com',
                'phone' => '965432109',
                'alt_phone' => null,
                'department' => 'LA LIBERTAD',
                'portfolio_id' => 2,
                'advisor_id' => 1, // Juan Perez
                'debt' => 6150.00,
                'account_number' => 'ACC-BBVA-2001',
            ],
            [
                'document_type' => 'DNI',
                'document_number' => '08765432', // Cero inicial conservado estrictamente
                'full_name' => 'ROSA ELVIRA FLORES PAREDES',
                'email' => 'rosa.flores@example.com',
                'phone' => '954321098',
                'alt_phone' => '987112233',
                'department' => 'LIMA',
                'portfolio_id' => 2,
                'advisor_id' => 2, // Maria Rodriguez
                'debt' => 1950.00,
                'account_number' => 'ACC-BBVA-2002',
            ],
            [
                'document_type' => 'DNI',
                'document_number' => '42981023',
                'full_name' => 'FERNANDO JOSE LINARES VILCA',
                'email' => 'fernando.linares@example.com',
                'phone' => '943210987',
                'alt_phone' => null,
                'department' => 'CUSCO',
                'portfolio_id' => 3,
                'advisor_id' => 1, // Juan Perez
                'debt' => 8400.00,
                'account_number' => 'ACC-IBK-3001',
            ],
        ];

        foreach ($sampleClients as $item) {
            $client = Client::updateOrCreate(
                [
                    'document_type' => $item['document_type'],
                    'document_number' => $item['document_number'],
                ],
                [
                    'full_name' => $item['full_name'],
                    'email' => $item['email'],
                    'phone' => $item['phone'],
                    'alt_phone' => $item['alt_phone'],
                    'department' => $item['department'],
                ]
            );

            $account = ClientAccount::updateOrCreate(
                [
                    'client_id' => $client->id,
                    'account_number' => $item['account_number'],
                ],
                [
                    'portfolio_id' => $item['portfolio_id'],
                    'capital_amount' => $item['debt'] * 0.85,
                    'interest_amount' => $item['debt'] * 0.15,
                    'total_debt' => $item['debt'],
                    'accumulated_payment' => 0.00,
                    'currency' => 'PEN',
                    'debt_age_bucket' => '180+ días',
                    'status' => 'activa',
                ]
            );

            Assignment::updateOrCreate(
                [
                    'client_account_id' => $account->id,
                    'assignment_period_id' => $period->id,
                ],
                [
                    'advisor_id' => $item['advisor_id'],
                    'assigned_at' => $now->copy()->startOfMonth(),
                    'status' => 'vigente',
                ]
            );
        }

        // 6. Gestiones de prueba derivadas de sp_gestiones
        $carlos = Client::where('document_number', '45892104')->first();
        $ana = Client::where('document_number', '71239845')->first();
        $miguel = Client::where('document_number', '10293847')->first();

        // Gestión 1: Carlos acepta Promesa de Pago
        $fingerprint1 = hash('sha256', "sp_gestiones|2026-11-02 09:30:00|45892104|987654321|PROMESA DE PAGO|1000.00|JUAN PEREZ");
        $int1 = Interaction::updateOrCreate(
            ['source_fingerprint' => $fingerprint1],
            [
                'sync_run_id' => $syncRun->id,
                'managed_at' => $now->copy()->subHours(2),
                'client_id' => $carlos->id,
                'advisor_id' => 1,
                'portfolio_id' => 1,
                'contact_result_id' => ContactResult::PROMESA_DE_PAGO, // ID 4
                'document_number' => $carlos->document_number,
                'phone' => $carlos->phone,
                'channel' => 'call',
                'duration_seconds' => 180,
                'observation' => 'Titular reconoce deuda y se compromete a abonar S/ 1,000 en agencia BCP.',
                'contact_type_raw' => 'CONTACTO DIRECTO',
                'result_type_raw' => 'PROMESA DE PAGO',
                'commitment_date_raw' => $today,
                'commitment_amount_raw' => 1000.00,
                'advisor_name_raw' => 'JUAN PEREZ',
                'portfolio_code_raw' => 'CARTERA A',
                'source_system' => 'ESCALL.sp_gestiones',
                'is_valid' => true,
            ]
        );

        $promise1 = PaymentPromise::updateOrCreate(
            ['interaction_id' => $int1->id],
            [
                'client_id' => $carlos->id,
                'advisor_id' => 1,
                'portfolio_id' => 1,
                'promise_date' => $today,
                'amount' => 1000.00,
                'status' => PaymentPromise::STATUS_VENCE_HOY,
                'notes' => 'Promesa vence hoy confirmada por el titular.',
            ]
        );

        // Gestión 2: Ana acepta Promesa de Pago
        $fingerprint2 = hash('sha256', "sp_gestiones|2026-11-02 10:15:00|71239845|976543210|PROMESA DE PAGO|500.00|JUAN PEREZ");
        $int2 = Interaction::updateOrCreate(
            ['source_fingerprint' => $fingerprint2],
            [
                'sync_run_id' => $syncRun->id,
                'managed_at' => $now->copy()->subHour(),
                'client_id' => $ana->id,
                'advisor_id' => 1,
                'portfolio_id' => 1,
                'contact_result_id' => ContactResult::PROMESA_DE_PAGO,
                'document_number' => $ana->document_number,
                'phone' => $ana->phone,
                'channel' => 'call',
                'duration_seconds' => 140,
                'observation' => 'Titular solicita plazo hasta fin de semana para cancelar cuota parcial.',
                'contact_type_raw' => 'CONTACTO DIRECTO',
                'result_type_raw' => 'PROMESA DE PAGO',
                'commitment_date_raw' => $now->copy()->addDays(3)->toDateString(),
                'commitment_amount_raw' => 500.00,
                'advisor_name_raw' => 'JUAN PEREZ',
                'portfolio_code_raw' => 'CARTERA A',
                'source_system' => 'ESCALL.sp_gestiones',
                'is_valid' => true,
            ]
        );

        PaymentPromise::updateOrCreate(
            ['interaction_id' => $int2->id],
            [
                'client_id' => $ana->id,
                'advisor_id' => 1,
                'portfolio_id' => 1,
                'promise_date' => $now->copy()->addDays(3)->toDateString(),
                'amount' => 500.00,
                'status' => PaymentPromise::STATUS_PENDIENTE,
                'notes' => 'Promesa pactada para fin de semana.',
            ]
        );

        // Gestión 3: Encargo en domicilio (Indirecto)
        $fingerprint3 = hash('sha256', "sp_gestiones|2026-11-02 08:50:00|10293847|965432109|ENCARGO EN DOMICILIO|0.00|JUAN PEREZ");
        Interaction::updateOrCreate(
            ['source_fingerprint' => $fingerprint3],
            [
                'sync_run_id' => $syncRun->id,
                'managed_at' => $now->copy()->subHours(3),
                'client_id' => $miguel->id,
                'advisor_id' => 1,
                'portfolio_id' => 2,
                'contact_result_id' => ContactResult::ENCARGO_EN_DOMICILIO, // ID 10
                'document_number' => $miguel->document_number,
                'phone' => $miguel->phone,
                'channel' => 'call',
                'duration_seconds' => 85,
                'observation' => 'Atendió su esposa, indica que titular llega a las 7pm.',
                'contact_type_raw' => 'INDIRECTO',
                'result_type_raw' => 'ENCARGO EN DOMICILIO(PAPA, MAMA, HERMANOS, CONYUGUE)',
                'commitment_date_raw' => null,
                'commitment_amount_raw' => null,
                'advisor_name_raw' => 'JUAN PEREZ',
                'portfolio_code_raw' => 'CARTERA B',
                'source_system' => 'ESCALL.sp_gestiones',
                'is_valid' => true,
            ]
        );

        // 7. Carga de archivo de pagos demostrativo y conciliación
        $adminUser = User::where('email', 'admin@escall.pe')->first();
        $fileImport = FileImport::create([
            'file_type' => FileImport::TYPE_PAYMENTS,
            'file_name' => 'pagos_banco_20261102.csv',
            'file_hash' => hash('sha256', 'sample_payment_data'),
            'period' => '202611',
            'total_rows' => 1,
            'valid_rows' => 1,
            'observed_rows' => 0,
            'status' => FileImport::STATUS_COMPLETED,
            'imported_by_user_id' => $adminUser?->id,
        ]);

        $payment = Payment::create([
            'file_import_id' => $fileImport->id,
            'client_id' => $carlos->id,
            'portfolio_id' => 1,
            'advisor_id' => 1,
            'client_account_id' => $carlos->accounts()->first()?->id,
            'account_code_raw' => 'ACC-BCP-1001',
            'payment_date' => $today,
            'amount' => 1000.00,
            'channel' => 'Ventanilla BCP',
            'operation_number' => 'OP-9823412',
            'raw_operation_type' => 'PAR',
            'advisor_name_raw' => 'JUAN PEREZ',
            'reconciliation_status' => Payment::STATUS_MATCHED,
            'reconciled' => true,
        ]);

        PaymentReconciliation::create([
            'payment_id' => $payment->id,
            'payment_promise_id' => $promise1->id,
            'reconciled_by_user_id' => $adminUser?->id,
            'reconciled_amount' => 1000.00,
            'reconciled_at' => $now,
            'notes' => 'Conciliación exacta contra promesa pactada de la fecha.',
        ]);

        $promise1->update([
            'status' => PaymentPromise::STATUS_CUMPLIDA,
            'fulfilled_at' => $now,
            'fulfilled_amount' => 1000.00,
        ]);

        // 8. Alertas operativas iniciales
        OperationalAlert::updateOrCreate(
            ['code' => 'PDP_EXPIRING_TODAY', 'advisor_id' => 1],
            [
                'title' => 'Promesas con vencimiento hoy',
                'description' => 'Tienes 1 compromiso de pago programado para cancelarse durante el día.',
                'severity' => OperationalAlert::SEVERITY_WARNING,
                'category' => 'pdp',
                'count' => 1,
                'target_route' => '/promises',
                'is_acknowledged' => false,
                'portfolio_id' => 1,
            ]
        );

        OperationalAlert::updateOrCreate(
            ['code' => 'CLIENTS_PENDING', 'advisor_id' => 1],
            [
                'title' => 'Clientes sin gestión en la semana',
                'description' => 'Existen 2 clientes asignados de alta prioridad sin contacto registrado.',
                'severity' => OperationalAlert::SEVERITY_INFO,
                'category' => 'coverage',
                'count' => 2,
                'target_route' => '/clients',
                'is_acknowledged' => false,
                'portfolio_id' => 1,
            ]
        );
    }
}
