<?php

namespace App\Console\Commands;

use App\Models\Payment;
use App\Services\DatabaseGuard;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class ImportProductionPaymentsCommand extends Command
{
    protected $signature = 'escall:import-production-payments
        {--month=2026-11 : Mes objetivo (YYYY-MM), opcional para filtrar por fecha_pago}
        {--source-connection= : Conexión de solo lectura (por defecto production_readonly)}
        {--dry-run : Valida sin insertar registros en escarperu_control}';

    protected $description = 'Importa pagos reales desde escarperu_production.pagos (sin duplicar con vw_pagos) con validación de cliente, cuenta, cartera e idempotencia.';

    public function handle(): int
    {
        $month = trim((string) $this->option('month'));
        $dryRun = (bool) $this->option('dry-run');
        $sourceConnName = (string) ($this->option('source-connection') ?: config('escall.production_readonly_connection', 'production_readonly'));

        try {
            $sourceDb = DB::connection($sourceConnName);
            DatabaseGuard::assertReadOnlyConnection($sourceConnName);
        } catch (Throwable $e) {
            $this->error('No se pudo validar la conexión de solo lectura a Production: ' . $e->getMessage());
            return self::FAILURE;
        }

        if (! Schema::connection($sourceConnName)->hasTable('pagos')) {
            $this->error("La tabla 'pagos' no existe en la conexión {$sourceConnName}.");
            return self::FAILURE;
        }

        $columns = Schema::connection($sourceConnName)->getColumnListing('pagos');
        $dateCol = in_array('fecha_pago', $columns, true) ? 'fecha_pago' : (in_array('payment_date', $columns, true) ? 'payment_date' : null);
        $amountCol = in_array('monto', $columns, true) ? 'monto' : (in_array('amount', $columns, true) ? 'amount' : null);
        $docCol = in_array('documento', $columns, true) ? 'documento' : (in_array('dni', $columns, true) ? 'dni' : (in_array('nro_documento', $columns, true) ? 'nro_documento' : null));
        $accCol = in_array('codigo_cuenta', $columns, true) ? 'codigo_cuenta' : (in_array('cuenta', $columns, true) ? 'cuenta' : (in_array('operacion', $columns, true) ? 'operacion' : null));
        $opCol = in_array('nro_operacion', $columns, true) ? 'nro_operacion' : (in_array('referencia', $columns, true) ? 'referencia' : null);
        $channelCol = in_array('canal', $columns, true) ? 'canal' : (in_array('banco', $columns, true) ? 'banco' : null);

        if (! $dateCol || ! $amountCol) {
            $this->error('La tabla pagos en origen no expone columnas reconocidas de fecha y monto.');
            return self::FAILURE;
        }

        $query = $sourceDb->table('pagos')->orderBy('id');
        if ($month !== '' && preg_match('/^\d{4}-\d{2}$/', $month)) {
            $start = Carbon::createFromFormat('Y-m', $month)->startOfMonth()->toDateString();
            $end = Carbon::createFromFormat('Y-m', $month)->endOfMonth()->toDateString();
            $query->whereBetween($dateCol, [$start, $end]);
        }

        $rows = $query->get();
        $imported = 0;
        $skipped = 0;
        $rejected = 0;
        $totalAmount = 0.0;

        foreach ($rows as $row) {
            $sourceId = (string) ($row->id ?? '');
            if ($sourceId === '') {
                $rejected++;
                continue;
            }

            $simKey = 'prod-pago-' . $sourceId;
            if (Payment::where('simulation_key', $simKey)->exists()) {
                $skipped++;
                continue;
            }

            $amount = round((float) ($row->{$amountCol} ?? 0), 2);
            $paymentDate = substr((string) ($row->{$dateCol} ?? ''), 0, 10);
            if ($amount <= 0 || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $paymentDate)) {
                $rejected++;
                continue;
            }

            $accountCode = $accCol ? trim((string) ($row->{$accCol} ?? '')) : '';
            $docNumber = $docCol ? trim((string) ($row->{$docCol} ?? '')) : '';

            $account = null;
            if ($accountCode !== '') {
                $account = DB::table('client_accounts')
                    ->where('is_demo', false)
                    ->where('account_number', $accountCode)
                    ->first(['id', 'client_id', 'portfolio_id']);
            }

            $clientId = $account?->client_id;
            $portfolioId = $account?->portfolio_id;
            if (! $clientId && $docNumber !== '') {
                $client = DB::table('clients')->where('is_demo', false)->where('document_number', $docNumber)->first(['id']);
                $clientId = $client?->id;
                if ($clientId && ! $portfolioId) {
                    $fallbackAcc = DB::table('client_accounts')->where('is_demo', false)->where('client_id', $clientId)->first(['id', 'portfolio_id']);
                    $account = $fallbackAcc;
                    $portfolioId = $fallbackAcc?->portfolio_id;
                }
            }

            if (! $dryRun) {
                Payment::create([
                    'client_id' => $clientId,
                    'portfolio_id' => $portfolioId,
                    'client_account_id' => $account?->id,
                    'account_code_raw' => $accountCode !== '' ? mb_substr($accountCode, 0, 60) : null,
                    'payment_date' => $paymentDate,
                    'amount' => $amount,
                    'channel' => $channelCol ? mb_substr((string) ($row->{$channelCol} ?? 'Bancario'), 0, 50) : 'Bancario',
                    'operation_number' => $opCol ? mb_substr((string) ($row->{$opCol} ?? $simKey), 0, 100) : $simKey,
                    'reconciliation_status' => $clientId ? Payment::STATUS_MATCHED : Payment::STATUS_UNMATCHED,
                    'reconciled' => (bool) $clientId,
                    'source_system' => 'escarperu_production.pagos',
                    'simulation_key' => $simKey,
                    'is_demo' => false,
                ]);
            }

            $imported++;
            $totalAmount += $amount;
        }

        $this->table(
            ['Origen', 'Mes', 'Leídos', $dryRun ? 'A importar' : 'Importados', 'Omitidos', 'Rechazados', 'Monto total'],
            [['pagos (sin vw_pagos)', $month ?: 'Todos', $rows->count(), $imported, $skipped, $rejected, 'S/ ' . number_format($totalAmount, 2)]]
        );

        return self::SUCCESS;
    }
}
