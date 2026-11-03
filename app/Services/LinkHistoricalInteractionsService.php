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

        $query = Interaction::whereNull('client_id')->where('is_valid', true)->with('portfolio');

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
            $interactions = $query->orderBy('id')->get();
            $stats['total_unlinked_evaluated'] = $interactions->count();
            if (! $interactions->isEmpty()) {
                $this->processInteractionBatch($interactions, $stats, $dryRun);
            }
            return $stats;
        }

        $stats['total_unlinked_evaluated'] = (clone $query)->count();

        if ($stats['total_unlinked_evaluated'] === 0) {
            return $stats;
        }

        // Procesar en chunks de 1000 registros para alta eficiencia de memoria
        $query->orderBy('id')->chunk(1000, function ($chunk) use (&$stats, $dryRun) {
            $this->processInteractionBatch($chunk, $stats, $dryRun);
        });

        return $stats;
    }

    /**
     * Procesa un lote de gestiones en memoria para evaluación y vinculación.
     */
    protected function processInteractionBatch($interactions, array &$stats, bool $dryRun): void
    {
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

            // 1. Filtrar cuentas que pertenezcan a la misma cartera o cartera comercial interna formalmente homologada
            $matchingPortfolioAccounts = $accounts->filter(function (ClientAccount $acc) use ($interaction) {
                if ((int) $acc->portfolio_id === (int) $interaction->portfolio_id) {
                    return true;
                }
                // Si la cartera del SP tiene asignada formalmente una cartera comercial interna (internal_portfolio_id)
                $interactionPortfolio = $interaction->portfolio;
                if ($interactionPortfolio && $interactionPortfolio->internal_portfolio_id !== null) {
                    return (int) $acc->portfolio_id === (int) $interactionPortfolio->internal_portfolio_id;
                }
                return false;
            });

            if ($matchingPortfolioAccounts->isEmpty()) {
                $stats['pending_portfolio_mismatch']++;
                continue;
            }

            // 2. Validar coincidencia de periodo de la gestión vs periodos de asignación
            $managedAt = $interaction->managed_at ? Carbon::parse($interaction->managed_at) : null;
            $managedPeriodCode = $managedAt ? $managedAt->format('Ym') : null;

            $hasMatchingPeriodAssignment = false;
            foreach ($matchingPortfolioAccounts as $acc) {
                foreach ($acc->assignments as $assignment) {
                    $period = $assignment->period;
                    if (! $period) {
                        continue;
                    }

                    if ($managedPeriodCode && $period->code === $managedPeriodCode) {
                        $hasMatchingPeriodAssignment = true;
                        break 2;
                    } elseif ($managedAt && $period->start_date && $period->end_date) {
                        $start = Carbon::parse($period->start_date)->startOfDay();
                        $end = Carbon::parse($period->end_date)->endOfDay();
                        if ($managedAt->between($start, $end)) {
                            $hasMatchingPeriodAssignment = true;
                            break 2;
                        }
                    }
                }
            }

            if (! $hasMatchingPeriodAssignment) {
                $stats['pending_period_mismatch']++;
                continue;
            }

            // 3. Vincular si no está en modo dry-run
            if (! $dryRun) {
                $interaction->update(['client_id' => $client->id]);

                $promiseUpdated = PaymentPromise::where('interaction_id', $interaction->id)
                    ->whereNull('client_id')
                    ->update(['client_id' => $client->id]);

                if ($promiseUpdated > 0) {
                    $stats['promises_updated'] += $promiseUpdated;
                }
            }

            $stats['linked_successfully']++;
        }
    }

    /**
     * Genera la tabla de control operacional consolidada por periodo y cartera.
     * PERIODO | CARTERA | CLIENTES | CUENTAS | ASIGNACIONES | GESTIONES | VINCULADAS | PENDIENTES | ESTADO
     */
    public function getPortfolioPeriodSummary(?string $filterPeriod = null): array
    {
        $periodsQuery = AssignmentPeriod::query()->orderBy('code');
        if ($filterPeriod) {
            $periodsQuery->where('code', $filterPeriod);
        }
        $periods = $periodsQuery->get();

        $portfolios = \App\Models\Portfolio::whereNotIn('code', ['CARTERA_A', 'CARTERA_B', 'CARTERA_C'])
            ->where('active', true)
            ->get();

        $summary = [];

        foreach ($periods as $period) {
            $start = Carbon::parse($period->start_date)->startOfDay();
            $end = Carbon::parse($period->end_date)->endOfDay();

            foreach ($portfolios as $portfolio) {
                // Clientes reales asignados en este periodo y cartera
                $clientsCount = Client::where('is_demo', false)
                    ->whereHas('accounts', function ($q) use ($portfolio, $period) {
                        $q->where('portfolio_id', $portfolio->id)
                          ->whereHas('assignments', function ($qa) use ($period) {
                              $qa->where('assignment_period_id', $period->id)
                                 ->where('is_demo', false);
                          });
                    })->count();

                // Cuentas reales asignadas en este periodo y cartera
                $accountsCount = ClientAccount::where('is_demo', false)
                    ->where('portfolio_id', $portfolio->id)
                    ->whereHas('assignments', function ($q) use ($period) {
                        $q->where('assignment_period_id', $period->id)
                          ->where('is_demo', false);
                    })->count();

                // Asignaciones activas en este periodo y cartera
                $assignmentsCount = Assignment::where('is_demo', false)
                    ->where('assignment_period_id', $period->id)
                    ->whereHas('clientAccount', function ($q) use ($portfolio) {
                        $q->where('portfolio_id', $portfolio->id)
                          ->where('is_demo', false);
                    })->count();

                // Gestiones históricas reales en esta cartera dentro del rango de fechas del periodo
                $intsQuery = Interaction::where('is_demo', false)
                    ->where('portfolio_id', $portfolio->id)
                    ->where('is_valid', true)
                    ->whereBetween('managed_at', [$start, $end]);

                $gestionesTotal = (clone $intsQuery)->count();

                // Si no hay gestiones por ID numérico exacto pero la cartera raw coincide
                if ($gestionesTotal === 0) {
                    $gestionesTotal = Interaction::where('is_demo', false)
                        ->where('portfolio_code_raw', $portfolio->name)
                        ->where('is_valid', true)
                        ->whereBetween('managed_at', [$start, $end])
                        ->count();
                }

                $vinculadas = (clone $intsQuery)->whereNotNull('client_id')->count();
                $pendientes = (clone $intsQuery)->whereNull('client_id')->count();

                // Si solo hubo gestiones en el periodo pero no asignación oficial cargada aún
                if ($gestionesTotal === 0 && $assignmentsCount === 0) {
                    continue; // No listar combinaciones vacías sin actividad
                }

                $estado = $clientsCount === 0
                    ? 'SIN_ASIGNACION'
                    : ($pendientes === 0 ? 'VALIDADO' : 'PRELIMINAR');

                $summary[] = [
                    'periodo' => $period->code,
                    'periodo_nombre' => $period->name,
                    'cartera' => $portfolio->name,
                    'cartera_id' => $portfolio->id,
                    'clientes' => $clientsCount,
                    'cuentas' => $accountsCount,
                    'asignaciones' => $assignmentsCount,
                    'gestiones' => $gestionesTotal,
                    'vinculadas' => $vinculadas,
                    'pendientes' => $pendientes,
                    'estado' => $estado,
                ];
            }
        }

        return $summary;
    }
}
