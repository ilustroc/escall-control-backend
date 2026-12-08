<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\PaymentReconciliation;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GenerateAcademicPaymentsCommand extends Command
{
    protected $signature = 'escall:generate-academic-payments
        {--year=2026 : Año calendario}
        {--months=9,10,11,12 : Meses separados por coma (50 por mes = 200 total)}
        {--count-per-month=50 : Pagos sintéticos por mes}
        {--seed=2026 : Semilla determinística para idempotencia}
        {--dry-run : Simula sin insertar registros}';

    protected $description = 'Genera 200 pagos sintéticos (Sep:50, Oct:50, Nov:50, Dic:50) EXCLUSIVAMENTE sobre el escenario académico (is_demo=true), sin tocar clientes ni saldos reales.';

    private const CHANNELS = [
        'BCP Transferencia',
        'BBVA Ventanilla',
        'Interbank Agente',
        'Yape / Plin',
        'Scotiabank Web',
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

        // Seleccionar EXCLUSIVAMENTE cuentas sintéticas del escenario académico (OP-ACAD-%, is_demo=true)
        $accounts = DB::table('client_accounts as ca')
            ->join('clients as c', 'c.id', '=', 'ca.client_id')
            ->join('assignments as asg', 'asg.client_account_id', '=', 'ca.id')
            ->join('advisors as adv', 'adv.id', '=', 'asg.advisor_id')
            ->where('ca.is_demo', true)
            ->where('c.is_demo', true)
            ->where('ca.account_number', 'like', 'OP-ACAD-%')
            ->select([
                'ca.id as account_id',
                'ca.client_id',
                'ca.portfolio_id',
                'ca.account_number',
                'ca.total_debt',
                'asg.advisor_id',
                'adv.name as advisor_name',
            ])
            ->orderBy('ca.id')
            ->get()
            ->values();

        if ($accounts->isEmpty()) {
            $this->error('No existen cuentas académicas (OP-ACAD-%). Ejecute primero: php artisan escall:generate-academic-interactions');
            return self::FAILURE;
        }

        $now = Carbon::now('America/Lima');
        $summaryRows = [];
        $totalCreated = 0;
        $totalSkipped = 0;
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
                $acc = $accounts[(($month * 37) + ($i * 11) + $seed) % $accounts->count()];
                $simKey = sprintf('acad-pay-%d-%04d%02d-%03d-acc%d', $seed, $year, $month, $i + 1, $acc->account_id);

                if (Payment::where('simulation_key', $simKey)->exists()) {
                    $skippedMonth++;
                    $totalSkipped++;
                    continue;
                }

                $day = 1 + (($i * 5 + $month * 3) % $maxDay);
                $paymentDate = sprintf('%04d-%02d-%02d', $year, $month, $day);
                $baseDebt = (float) ($acc->total_debt > 0 ? $acc->total_debt : 800.00);
                $ratio = (20 + (($i * 13 + $month * 7) % 45)) / 100;
                $amount = round(max(80.00, min($baseDebt, $baseDebt * $ratio)), 2);

                if (! $dryRun) {
                    $payment = Payment::create([
                        'client_id' => $acc->client_id,
                        'portfolio_id' => $acc->portfolio_id,
                        'advisor_id' => $acc->advisor_id,
                        'client_account_id' => $acc->account_id,
                        'account_code_raw' => $acc->account_number,
                        'payment_date' => $paymentDate,
                        'amount' => $amount,
                        'channel' => self::CHANNELS[($i + $month) % count(self::CHANNELS)],
                        'operation_number' => sprintf('ACADP%04d%02d%02d%03d', $year, $month, $day, $i + 1),
                        'raw_operation_type' => $amount >= ($baseDebt * 0.9) ? 'PPC' : 'PAR',
                        'advisor_name_raw' => $acc->advisor_name,
                        'reconciliation_status' => Payment::STATUS_MATCHED,
                        'reconciled' => true,
                        'source_system' => 'academic_simulation',
                        'simulation_key' => $simKey,
                        'is_demo' => true,
                    ]);

                    // Conciliar únicamente promesas del escenario académico (is_demo = true)
                    $promise = PaymentPromise::where('is_demo', true)
                        ->where('client_id', $acc->client_id)
                        ->whereIn('status', [PaymentPromise::STATUS_PENDIENTE, PaymentPromise::STATUS_VENCE_HOY])
                        ->orderBy('promise_date')
                        ->first();

                    if ($promise) {
                        PaymentReconciliation::create([
                            'payment_id' => $payment->id,
                            'payment_promise_id' => $promise->id,
                            'reconciled_amount' => $amount,
                            'reconciled_at' => Carbon::parse($paymentDate . ' 16:30:00', 'America/Lima'),
                            'notes' => 'Conciliación automática escenario académico.',
                        ]);
                        $promise->update([
                            'status' => $amount >= (float) $promise->amount
                                ? PaymentPromise::STATUS_CUMPLIDA
                                : PaymentPromise::STATUS_PARCIAL,
                        ]);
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

        $this->table(['Mes', $dryRun ? 'A crear (dry-run)' : 'Creados', 'Omitidos', 'Monto sintético'], $summaryRows);
        $this->info(sprintf(
            '%s Total pagos académicos: %d | Omitidos: %d | Total: S/ %s (clientes reales intactos).',
            $dryRun ? '[DRY-RUN]' : '[OK]',
            $totalCreated,
            $totalSkipped,
            number_format($totalAmount, 2)
        ));

        return self::SUCCESS;
    }
}
