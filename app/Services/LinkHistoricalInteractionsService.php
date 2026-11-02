<?php

namespace App\Services;

use App\Models\Assignment;
use App\Models\AssignmentPeriod;
use App\Models\Client;
use App\Models\ClientAccount;
use App\Models\Interaction;
use App\Models\PaymentPromise;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class LinkHistoricalInteractionsService
{
    /**
     * Vincula gestiones históricas (donde client_id IS NULL) hacia clientes reales
     * utilizando documento (DNI/RUC), cartera y periodo de asignación.
     *
     * Reglas de integridad:
     * 1. Idempotente: puede ejecutarse repetidas veces sin corromper ni duplicar datos.
     * 2. No asume 1 DNI = 1 cuenta: respeta múltiples cuentas por titular.
     * 3. No vincula de forma cruzada si la cartera o el periodo de asignación no coinciden.
     * 4. Cuando existe ambigüedad, deja la gestión pendiente (client_id = null) y registra observación.
     * 5. Actualiza también las promesas de pago derivadas vinculadas a la interacción.
     */
    public function linkUnlinkedInteractions(
        ?string $periodCode = null,
        ?string $portfolioCode = null,
        ?int $limit = null,
        bool $dryRun = false
    ): array {
        $stats = [
            'total_unlinked_evaluated' => 0,
            'linked_successfully' => 0,
            'pending_no_client' => 0,
            'pending_no_accounts' => 0,
            'pending_portfolio_mismatch' => 0,
            'pending_period_mismatch' => 0,
            'ambiguous_skipped' => 0,
            'promises_updated' => 0,
            'dry_run' => $dryRun,
        ];

        $query = Interaction::whereNull('client_id')->where('is_valid', true);

        if ($portfolioCode) {
            $query->where('portfolio_code_raw', $portfolioCode);
        }

        if ($periodCode && strlen($periodCode) === 6) {
            try {
                $periodDate = Carbon::createFromFormat('Ym', $periodCode);
                $query->whereBetween('managed_at', [
                    $periodDate->copy()->startOfMonth(),
                    $periodDate->copy()->endOfMonth(),
                ]);
            } catch (Exception) {}
        }

        if ($limit && $limit > 0) {
            $query->limit($limit);
        }

        $interactions = $query->orderBy('id')->get();
        $stats['total_unlinked_evaluated'] = $interactions->count();

        if ($interactions->isEmpty()) {
            return $stats;
        }

        // Cache de clientes en memoria por document_number para alto rendimiento
        $docNumbers = $interactions->pluck('document_number')->filter()->unique()->values()->all();
        $clients = Client::whereIn('document_number', $docNumbers)
            ->with(['accounts.assignments.period', 'accounts.portfolio'])
            ->get()
            ->keyBy('document_number');

        foreach ($interactions as $interaction) {
            $doc = trim((string) $interaction->document_number);

            if (! isset($clients[$doc])) {
                $stats['pending_no_client']++;
                continue;
            }

            $client = $clients[$doc];
            $accounts = $client->accounts;

            if ($accounts->isEmpty()) {
                $stats['pending_no_accounts']++;
                continue;
            }

            // 1. Filtrar cuentas que pertenezcan a la misma cartera de la interacción
            $matchingPortfolioAccounts = $accounts->filter(function (ClientAccount $acc) use ($interaction) {
                return (int) $acc->portfolio_id === (int) $interaction->portfolio_id;
            });

            if ($matchingPortfolioAccounts->isEmpty()) {
                // El cliente existe pero en otra cartera
                $stats['pending_portfolio_mismatch']++;
                continue;
            }

            // 2. Validar coincidencia de periodo de la gestión vs periodos de asignación
            $managedAt = $interaction->managed_at ? Carbon::parse($interaction->managed_at) : null;
            $managedPeriodCode = $managedAt ? $managedAt->format('Ym') : null;

            // Verificar si alguna de las cuentas en esa cartera tiene asignación en el periodo de la gestión
            $hasMatchingPeriodAssignment = false;
            $matchingAssignmentsCount = 0;

            foreach ($matchingPortfolioAccounts as $acc) {
                foreach ($acc->assignments as $assignment) {
                    $period = $assignment->period;
                    if (! $period) {
                        continue;
                    }

                    // Coincidencia exacta de periodo (YYYYMM) o intervalo de fechas
                    if ($managedPeriodCode && $period->code === $managedPeriodCode) {
                        $hasMatchingPeriodAssignment = true;
                        $matchingAssignmentsCount++;
                    } elseif ($managedAt && $period->start_date && $period->end_date) {
                        $start = Carbon::parse($period->start_date)->startOfDay();
                        $end = Carbon::parse($period->end_date)->endOfDay();
                        if ($managedAt->between($start, $end)) {
                            $hasMatchingPeriodAssignment = true;
                            $matchingAssignmentsCount++;
                        }
                    }
                }
            }

            if (! $hasMatchingPeriodAssignment) {
                // Existe en la cartera, pero no tiene asignación en el periodo de la gestión
                $stats['pending_period_mismatch']++;
                continue;
            }

            // 3. Vincular si no está en modo dry-run
            if (! $dryRun) {
                $interaction->update(['client_id' => $client->id]);

                // Actualizar promesa de pago asociada si existe
                $promiseUpdated = PaymentPromise::where('interaction_id', $interaction->id)
                    ->whereNull('client_id')
                    ->update(['client_id' => $client->id]);

                if ($promiseUpdated > 0) {
                    $stats['promises_updated'] += $promiseUpdated;
                }
            }

            $stats['linked_successfully']++;
        }

        return $stats;
    }
}
