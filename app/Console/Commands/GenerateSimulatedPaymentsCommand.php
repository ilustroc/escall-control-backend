<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\PaymentReconciliation;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GenerateSimulatedPaymentsCommand extends Command
{
    protected $signature = 'escall:generate-simulated-payments
        {--year=2026 : Año calendario de los pagos}
        {--months=9,10,11,12 : Meses separados por coma (ej. 9,10,11,12)}
        {--count-per-month=50 : Cantidad de pagos por mes}
        {--seed=2026 : Semilla determinística para idempotencia}
        {--dry-run : Simula sin insertar registros en base de datos}';

    protected $description = 'Genera pagos simulados trazables (source_system=simulation) asociados a clientes y cuentas reales de escarperu_control.';

    private const CHANNELS = [
        'BCP Transferencia',
        'BBVA Ventanilla',
        'Interbank Agente',
        'Yape / Plin',
        'Scotiabank Web',
        'BCP Agente',
    ];

    public function handle(): int
    {
        $year = (int) $this->option('year');
        $months = array_values(array_filter(
            array_map('intval', explode(',', (string) $this->option('months'))),
            fn (int $m) => $m >= 1 && $m <= 12
        ));
        $countPerMonth = max(1, (int) $this->option('count-per-month'));
        $seed = (int) $this->option('seed');
        $dryRun = (bool) $this->option('dry-run');

        if (empty($months)) {
            $this->error('Debe especificar al menos un mes válido (1..12).');
            return self::FAILURE;
        }

        // Seleccionar cuentas reales de clientes reales (excluyendo demo y carteras DEMO)
        $poolLimit = max(500, count($months) * $countPerMonth * 2);
        $accounts = DB::table('client_accounts as ca')
            ->join('clients as c', 'c.id', '=', 'ca.client_id')
            ->join('portfolios as p', 'p.id', '=', 'ca.portfolio_id')
            ->where('ca.is_demo', false)
            ->where('c.is_demo', false)
            ->whereNotIn('p.code', ['CARTERA_A', 'CARTERA_B', 'CARTERA_C'])
            ->select([
                'ca.id as account_id',
                'ca.client_id',
                'ca.portfolio_id',
                'ca.account_number',
                'ca.total_debt',
            ])
            ->orderBy('ca.id')
            ->limit($poolLimit)
            ->get()
            ->values();

        if ($accounts->isEmpty()) {
            $this->warn('No se encontraron cuentas reales (is_demo=0) en client_accounts. No se generaron pagos.');
            return self::SUCCESS;
        }

        // Mapa de asesores activos para atribución coherente
        $activeAdvisors = DB::table('advisors')
            ->where('active', true)
            ->orderBy('id')
            ->get(['id', 'name'])
            ->values();

        $accountAdvisorMap = DB::table('assignments')
            ->whereIn('client_account_id', $accounts->pluck('account_id'))
            ->whereNotNull('advisor_id')
            ->orderByDesc('id')
            ->get(['client_account_id', 'advisor_id'])
            ->unique('client_account_id')
            ->pluck('advisor_id', 'client_account_id');

        mt_srand($seed);
        $now = Carbon::now('America/Lima');
        $summaryRows = [];
        $totalCreated = 0;
        $totalSkipped = 0;
        $totalReconciledPromises = 0;
        $totalAmount = 0.0;

        foreach ($months as $month) {
            $createdMonth = 0;
            $skippedMonth = 0;
            $amountMonth = 0.0;

            $daysInMonth = Carbon::create($year, $month, 1)->daysInMonth;
            $maxDay = ($year === (int) $now->year && $month === (int) $now->month)
                ? max(1, min($daysInMonth, (int) $now->day))
                : $daysInMonth;

            for ($i = 0; $i < $countPerMonth; $i++) {
                $accIndex = (($month * 131) + ($i * 17) + $seed) % $accounts->count();
                $acc = $accounts[$accIndex];

                $simKey = sprintf('sim-pay-%d-%04d%02d-%03d-acc%d', $seed, $year, $month, $i + 1, $acc->account_id);
                if (Payment::where('simulation_key', $simKey)->exists()) {
                    $skippedMonth++;
                    $totalSkipped++;
                    continue;
                }

                $day = 1 + (($i * 7 + $month * 3) % $maxDay);
                $paymentDate = sprintf('%04d-%02d-%02d', $year, $month, $day);

                $baseDebt = (float) ($acc->total_debt > 0 ? $acc->total_debt : 650.00);
                $ratio = (18 + (($i * 13 + $month * 5) % 45)) / 100; // 18%..62%
                $amount = round(max(65.00, min($baseDebt, min(4200.00, $baseDebt * $ratio))), 2);

                $advisorId = $accountAdvisorMap[$acc->account_id] ?? null;
                $advisorName = null;
                if (! $advisorId && $activeAdvisors->isNotEmpty()) {
                    $adv = $activeAdvisors[($i + $month) % $activeAdvisors->count()];
                    $advisorId = $adv->id;
                    $advisorName = $adv->name;
                } elseif ($advisorId && $activeAdvisors->isNotEmpty()) {
                    $found = $activeAdvisors->firstWhere('id', $advisorId);
                    $advisorName = $found?->name;
                }

                $channel = self::CHANNELS[($i + $month) % count(self::CHANNELS)];
                $isReconciled = (($i + $month) % 5) !== 0; // 80% conciliado, 20% registrado
                $opNumber = sprintf('OP%04d%02d%02d%04d', $year, $month, $day, ($i + 1) * 19 + $month);

                if (! $dryRun) {
                    $payment = Payment::create([
                        'client_id' => $acc->client_id,
                        'portfolio_id' => $acc->portfolio_id,
                        'advisor_id' => $advisorId,
                        'client_account_id' => $acc->account_id,
                        'account_code_raw' => mb_substr((string) $acc->account_number, 0, 60),
                        'payment_date' => $paymentDate,
                        'amount' => $amount,
                        'channel' => $channel,
                        'operation_number' => $opNumber,
                        'raw_operation_type' => $amount >= ($baseDebt * 0.95) ? 'PPC' : 'PAR',
                        'advisor_name_raw' => $advisorName,
                        'reconciliation_status' => $isReconciled ? Payment::STATUS_MATCHED : Payment::STATUS_UNMATCHED,
                        'reconciled' => $isReconciled,
                        'source_system' => 'simulation',
                        'simulation_key' => $simKey,
                        'is_demo' => false,
                    ]);

                    // Si existe promesa pendiente compatible para el titular, conciliarla
                    $promise = PaymentPromise::where('is_demo', false)
                        ->where('client_id', $acc->client_id)
                        ->whereIn('status', [PaymentPromise::STATUS_PENDIENTE, PaymentPromise::STATUS_VENCE_HOY, PaymentPromise::STATUS_PARCIAL])
                        ->orderBy('promise_date')
                        ->first();

                    if ($promise) {
                        PaymentReconciliation::create([
                            'payment_id' => $payment->id,
                            'payment_promise_id' => $promise->id,
                            'reconciled_amount' => $amount,
                            'reconciled_at' => Carbon::parse($paymentDate . ' 17:00:00', 'America/Lima'),
                            'notes' => 'Conciliación automática por coincidencia de titular y periodo.',
                        ]);
                        $promise->update([
                            'status' => $amount >= (float) $promise->amount
                                ? PaymentPromise::STATUS_CUMPLIDA
                                : PaymentPromise::STATUS_PARCIAL,
                        ]);
                        $totalReconciledPromises++;
                    }
                }

                $createdMonth++;
                $totalCreated++;
                $amountMonth += $amount;
                $totalAmount += $amount;
            }

            $summaryRows[] = [
                sprintf('%04d-%02d', $year, $month),
                $createdMonth,
                $skippedMonth,
                'S/ ' . number_format($amountMonth, 2),
            ];
        }

        $this->table(['Mes', $dryRun ? 'A crear (dry-run)' : 'Creados', 'Omitidos (existentes)', 'Monto total'], $summaryRows);
        $this->info(sprintf(
            '%s Total pagos: %d | Omitidos: %d | Promesas conciliadas: %d | Recaudación: S/ %s',
            $dryRun ? '[DRY-RUN]' : '[OK]',
            $totalCreated,
            $totalSkipped,
            $totalReconciledPromises,
            number_format($totalAmount, 2)
        ));

        return self::SUCCESS;
    }
}
