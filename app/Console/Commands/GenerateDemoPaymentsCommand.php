<?php

namespace App\Console\Commands;

use App\Support\OfficialTypificationCatalog;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class GenerateDemoPaymentsCommand extends Command
{
    protected $signature = 'escall:generate-demo-payments
                            {--year=2026 : Año calendario de la simulación}
                            {--count=15000 : Cantidad de pagos simulados a generar}
                            {--seed=2026 : Semilla determinista para reproducibilidad}
                            {--dry-run : Simular distribución sin escribir en base de datos}';

    protected $description = 'Genera pagos, clientes, cuentas y promesas sintéticas reproducibles (is_demo=true, source_system=simulation) exclusivamente en una base de demostración aislada.';

    public const FORBIDDEN_DATABASES = [
        'escarperu_control',
        'escarperu_production',
        'escarperu_software',
        'escall',
    ];

    public function handle(): int
    {
        $year = max(2020, min((int) $this->option('year'), 2030));
        $count = max(1, min((int) $this->option('count'), 50000));
        $seed = (int) $this->option('seed');
        $dryRun = (bool) $this->option('dry-run');

        try {
            $activeDb = self::assertExclusiveDemoDatabase();
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info("ESCALL Control — Simulador reproducible de pagos ({$year})");
        $this->line("Base activa: {$activeDb} | Registros: {$count} | Semilla: {$seed} | Modo: ".($dryRun ? 'DRY-RUN' : 'ESCRITURA'));

        // Distribución agregada referencial de las 3 carteras comerciales (sin copiar PII real)
        $portfoliosSpec = [
            ['code' => 'KP_INVEST', 'name' => 'KP INVEST', 'weight' => 40],
            ['code' => 'TEC_CENTER', 'name' => 'TEC CENTER', 'weight' => 35],
            ['code' => 'EXPERTIS', 'name' => 'EXPERTIS', 'weight' => 25],
        ];

        $startTs = Carbon::create($year, 1, 1, 8, 0, 0, 'America/Lima')->timestamp;
        $endTs = Carbon::create($year, 12, 7, 18, 0, 0, 'America/Lima')->timestamp;

        if ($dryRun) {
            $this->table(
                ['Cartera', 'Participación (%)', 'Pagos proyectados'],
                array_map(fn ($p) => [$p['name'], $p['weight'].'%', (int) round($count * $p['weight'] / 100)], $portfoliosSpec)
            );
            $this->info('DRY-RUN completado sin escrituras.');

            return self::SUCCESS;
        }

        DB::disableQueryLog();
        mt_srand($seed);
        $now = Carbon::now('America/Lima')->toDateTimeString();

        // 1. Asegurar las 3 carteras y catálogo oficial en la base de demostración
        $portfolioIds = [];
        foreach ($portfoliosSpec as $spec) {
            $existing = DB::table('portfolios')->where('code', $spec['code'])->orWhere('name', $spec['name'])->first();
            $portfolioIds[$spec['code']] = $existing
                ? (int) $existing->id
                : (int) DB::table('portfolios')->insertGetId([
                    'code' => $spec['code'],
                    'name' => $spec['name'],
                    'description' => 'Cartera de simulación estadística',
                    'active' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
        }

        $codeToResultId = OfficialTypificationCatalog::syncToDatabase();
        $promiseResultId = $codeToResultId['PPM'] ?? array_values($codeToResultId)[0];

        // 2. Crear pool de clientes y cuentas sintéticas DEMO (sin copiar datos reales)
        $clientPoolSize = min(max(50, (int) ceil($count / 15)), 1500);
        $syntheticAccounts = [];

        DB::transaction(function () use ($clientPoolSize, $portfoliosSpec, $portfolioIds, $now, &$syntheticAccounts): void {
            for ($i = 1; $i <= $clientPoolSize; $i++) {
                $doc = sprintf('DEMO-%06d', $i);
                $existingClient = DB::table('clients')->where('document_number', $doc)->first();
                $clientId = $existingClient
                    ? (int) $existingClient->id
                    : (int) DB::table('clients')->insertGetId([
                        'document_type' => 'DEMO',
                        'document_number' => $doc,
                        'full_name' => sprintf('TITULAR SIMULADO %06d', $i),
                        'phone' => sprintf('900%06d', $i),
                        'department' => 'LIMA',
                        'is_demo' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                $roll = $i % 100;
                $pCode = $roll < 40 ? 'KP_INVEST' : ($roll < 75 ? 'TEC_CENTER' : 'EXPERTIS');
                $pid = $portfolioIds[$pCode];
                $accNum = sprintf('DEMO-OP-%06d', $i);

                $existingAcc = DB::table('client_accounts')->where('account_number', $accNum)->first();
                $accId = $existingAcc
                    ? (int) $existingAcc->id
                    : (int) DB::table('client_accounts')->insertGetId([
                        'client_id' => $clientId,
                        'portfolio_id' => $pid,
                        'account_number' => $accNum,
                        'capital_amount' => number_format(mt_rand(400, 8500), 6, '.', ''),
                        'interest_amount' => '0.000000',
                        'total_debt' => number_format(mt_rand(600, 12000), 6, '.', ''),
                        'accumulated_payment' => '0.000000',
                        'currency' => 'PEN',
                        'status' => 'activa',
                        'payment_status' => 'SIMULADO',
                        'is_demo' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                $syntheticAccounts[] = [
                    'client_id' => $clientId,
                    'account_id' => $accId,
                    'account_number' => $accNum,
                    'portfolio_id' => $pid,
                    'doc' => $doc,
                ];
            }
        });

        // 3. Generar pagos reproducibles SIM-{year}-{seq} en lotes de 1000
        $channels = ['BCP', 'BBVA', 'INTERBANK', 'SCOTIABANK', 'YAPE', 'AGENTE'];
        $types = ['parcial', 'cuota', 'cancelacion_total'];
        $batchSize = 1000;
        $insertedPayments = 0;
        $insertedPromises = 0;
        $skippedPayments = 0;
        $poolCount = count($syntheticAccounts);

        for ($offset = 0; $offset < $count; $offset += $batchSize) {
            $end = min($count, $offset + $batchSize);
            $refs = [];
            for ($seq = $offset + 1; $seq <= $end; $seq++) {
                $refs[] = sprintf('SIM-%d-%06d', $year, $seq);
            }
            $existingRefs = DB::table('payments')->whereIn('operation_number', $refs)->pluck('operation_number')->flip()->all();

            $paymentRows = [];
            $promiseSeedRows = [];

            for ($seq = $offset + 1; $seq <= $end; $seq++) {
                $ref = sprintf('SIM-%d-%06d', $year, $seq);
                if (isset($existingRefs[$ref])) {
                    $skippedPayments++;
                    continue;
                }

                $acc = $syntheticAccounts[mt_rand(0, $poolCount - 1)];
                $payTs = mt_rand($startTs, $endTs);
                $payDate = Carbon::createFromTimestamp($payTs, 'America/Lima')->toDateString();
                $type = $types[mt_rand(0, 2)];
                $amount = match ($type) {
                    'cancelacion_total' => round(mt_rand(120000, 950000) / 100, 2),
                    'cuota' => round(mt_rand(15000, 120000) / 100, 2),
                    default => round(mt_rand(5000, 65000) / 100, 2),
                };
                $isReconciled = (mt_rand(1, 100) <= 72);

                $paymentRows[] = [
                    'client_id' => $acc['client_id'],
                    'client_account_id' => $acc['account_id'],
                    'portfolio_id' => $acc['portfolio_id'],
                    'advisor_id' => null,
                    'payment_date' => $payDate,
                    'amount' => $amount,
                    'operation_number' => $ref,
                    'channel' => $channels[mt_rand(0, count($channels) - 1)],
                    'account_code_raw' => $acc['account_number'],
                    'reconciliation_status' => $isReconciled ? 'conciliado' : 'pendiente',
                    'reconciled' => $isReconciled,
                    'source_system' => 'simulation',
                    'is_demo' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];

                // Generar promesa simulada relacionada para ~10% de los pagos
                if ($seq % 10 === 0) {
                    $promiseSeedRows[] = [
                        'acc' => $acc,
                        'ref' => $ref,
                        'date' => $payDate,
                        'amount' => $amount,
                        'reconciled' => $isReconciled,
                    ];
                }
            }

            DB::transaction(function () use ($paymentRows, $promiseSeedRows, $promiseResultId, $now, &$insertedPayments, &$insertedPromises): void {
                if (! empty($paymentRows)) {
                    DB::table('payments')->insert($paymentRows);
                    $insertedPayments += count($paymentRows);
                }

                foreach ($promiseSeedRows as $ps) {
                    $fp = hash('sha256', 'simulation:interaction:'.$ps['ref']);
                    if (DB::table('interactions')->where('source_fingerprint', $fp)->exists()) {
                        continue;
                    }
                    $intId = (int) DB::table('interactions')->insertGetId([
                        'source_fingerprint' => $fp,
                        'managed_at' => $ps['date'].' 10:00:00',
                        'client_id' => $ps['acc']['client_id'],
                        'client_account_id' => $ps['acc']['account_id'],
                        'advisor_id' => null,
                        'portfolio_id' => $ps['acc']['portfolio_id'],
                        'contact_result_id' => $promiseResultId,
                        'document_number' => $ps['acc']['doc'],
                        'channel' => 'call',
                        'observation' => 'Gestión simulada asociada a '.$ps['ref'],
                        'result_type_raw' => 'PPM',
                        'commitment_date_raw' => $ps['date'],
                        'commitment_amount_raw' => number_format((float) $ps['amount'], 6, '.', ''),
                        'source_system' => 'simulation',
                        'is_valid' => true,
                        'is_demo' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);

                    DB::table('payment_promises')->insert([
                        'interaction_id' => $intId,
                        'client_id' => $ps['acc']['client_id'],
                        'advisor_id' => null,
                        'portfolio_id' => $ps['acc']['portfolio_id'],
                        'promise_date' => $ps['date'],
                        'amount' => number_format((float) $ps['amount'], 6, '.', ''),
                        'status' => $ps['reconciled'] ? 'cumplida' : 'pendiente',
                        'fulfilled_at' => $ps['reconciled'] ? $ps['date'].' 15:00:00' : null,
                        'fulfilled_amount' => $ps['reconciled'] ? number_format((float) $ps['amount'], 6, '.', '') : null,
                        'source_system' => 'simulation',
                        'notes' => 'Promesa simulada '.$ps['ref'],
                        'is_demo' => true,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $insertedPromises++;
                }
            });

            gc_collect_cycles();
        }

        $this->table(
            ['Métrica de simulación', 'Cantidad'],
            [
                ['Clientes sintéticos DEMO', $clientPoolSize],
                ['Pagos simulados insertados', $insertedPayments],
                ['Pagos omitidos (ya existentes)', $skippedPayments],
                ['Promesas simuladas creadas', $insertedPromises],
            ]
        );

        return self::SUCCESS;
    }

    /**
     * Exige una base exclusiva de demostración y rechaza escarperu_control, escarperu_production y bases operativas.
     */
    public static function assertExclusiveDemoDatabase(): string
    {
        $conn = DB::connection();
        $driver = $conn->getDriverName();

        if ($driver === 'sqlite' && app()->environment('testing')) {
            return (string) $conn->getDatabaseName();
        }

        $activeDb = strtolower(trim((string) ($conn->selectOne('SELECT DATABASE() AS db')->db ?? $conn->getDatabaseName())));

        if (in_array($activeDb, self::FORBIDDEN_DATABASES, true)) {
            throw new RuntimeException(
                "Bloqueado por seguridad: escall:generate-demo-payments NO puede ejecutarse sobre la base operativa '{$activeDb}'. Utilice una base exclusiva de demostración (ej. escarperu_control_demo)."
            );
        }

        $allowedDemoDb = strtolower(trim((string) env('ESCALL_DEMO_SIMULATION_DATABASE', '')));
        $looksLikeDemo = str_contains($activeDb, 'demo') || str_contains($activeDb, 'sim') || str_contains($activeDb, 'test');

        if (! $looksLikeDemo && ($allowedDemoDb === '' || $activeDb !== $allowedDemoDb)) {
            throw new RuntimeException(
                "Bloqueado por seguridad: la base '{$activeDb}' no está identificada como base exclusiva de demostración."
            );
        }

        return $activeDb;
    }
}
