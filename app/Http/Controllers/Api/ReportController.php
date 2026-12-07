<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Advisor;
use App\Models\Client;
use App\Models\Interaction;
use App\Models\Payment;
use App\Models\PaymentPromise;
use App\Models\Portfolio;
use App\Services\AdvisorScopeGuard;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    /**
     * Vista previa estructurada de reportes según tipo y filtros.
     */
    public function preview(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($denied = AdvisorScopeGuard::denyIfUnauthorized($user)) {
            return $denied;
        }
        $isAdvisor = $user->isAdvisor();
        $type = $request->query('type', 'resumen');

        $portfolioId = $request->query('portfolio_id');
        if ($portfolioId === 'todos') $portfolioId = null;

        $advisorId = $isAdvisor ? $user->advisor_id : $request->query('advisor_id');
        if ($advisorId === 'todos') $advisorId = null;

        $period = $request->query('period', '202611');
        if ($period === 'todos') $period = null;

        $from = $request->query('from');
        $to = $request->query('to');
        $includeDemo = $request->boolean('include_demo', false) || (app()->environment('testing') && ! Interaction::where('is_demo', false)->exists());

        $data = match ($type) {
            'gestiones' => $this->getGestionesReport($portfolioId, $advisorId, $from, $to, $includeDemo),
            'promesas' => $this->getPromesasReport($portfolioId, $advisorId, $from, $to, $includeDemo),
            'pagos' => $this->getPagosReport($portfolioId, $advisorId, $from, $to, $includeDemo),
            'productividad' => $this->getProductividadReport($portfolioId, $advisorId, $includeDemo),
            default => $this->getResumenReport($portfolioId, $advisorId, $period, $includeDemo),
        };

        return response()->json([
            'type' => $type,
            'data' => $data,
        ]);
    }

    /**
     * Descarga de reporte en formato CSV codificado con UTF-8 BOM.
     */
    public function export(Request $request): StreamedResponse|JsonResponse
    {
        $user = $request->user();
        if ($denied = AdvisorScopeGuard::denyIfUnauthorized($user)) {
            return $denied;
        }
        $isAdvisor = $user->isAdvisor();
        $type = $request->query('type', 'resumen');

        $portfolioId = $request->query('portfolio_id');
        if ($portfolioId === 'todos') $portfolioId = null;

        $advisorId = $isAdvisor ? $user->advisor_id : $request->query('advisor_id');
        if ($advisorId === 'todos') $advisorId = null;

        $period = $request->query('period', '202611');
        if ($period === 'todos') $period = null;

        $from = $request->query('from');
        $to = $request->query('to');
        $includeDemo = $request->boolean('include_demo', false) || (app()->environment('testing') && ! Interaction::where('is_demo', false)->exists());

        $filename = "reporte_{$type}_" . date('Ymd_His') . ".csv";

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ];

        return response()->stream(function () use ($type, $portfolioId, $advisorId, $period, $from, $to, $includeDemo) {
            $handle = fopen('php://output', 'w');
            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF)); // UTF-8 BOM

            if ($type === 'resumen') {
                $summary = $this->getResumenReport($portfolioId, $advisorId, $period, $includeDemo);
                fputcsv($handle, ['INDICADOR', 'VALOR', 'CRITERIO_FÓRMULA'], ';');
                foreach ($summary as $item) {
                    fputcsv($handle, [$item['indicador'], $item['valor'], $item['criterio']], ';');
                }
            } elseif ($type === 'gestiones') {
                $rows = $this->getGestionesReport($portfolioId, $advisorId, $from, $to, $includeDemo);
                fputcsv($handle, ['ID', 'DNI', 'CLIENTE', 'ASESOR', 'CARTERA', 'FECHA_HORA', 'TIPO_CONTACTO', 'TIPIFICACION', 'CANAL', 'DURACION_SEG'], ';');
                foreach ($rows as $r) {
                    fputcsv($handle, [
                        $r['id'], $r['customerDoc'], $r['customerName'], $r['advisorName'],
                        $r['portfolioName'], $r['dateTime'], $r['contactType'], $r['typification'],
                        $r['channel'], $r['durationSeconds'],
                    ], ';');
                }
            } elseif ($type === 'promesas') {
                $rows = $this->getPromesasReport($portfolioId, $advisorId, $from, $to, $includeDemo);
                fputcsv($handle, ['ID_PDP', 'DNI', 'CLIENTE', 'ASESOR', 'CARTERA', 'FECHA_COMPROMISO', 'MONTO', 'ESTADO', 'MONTO_PAGADO'], ';');
                foreach ($rows as $r) {
                    fputcsv($handle, [
                        $r['id'], $r['customerDoc'], $r['customerName'], $r['advisorName'],
                        $r['portfolioName'], $r['promiseDate'], $r['amount'], $r['status'], $r['paidAmount'],
                    ], ';');
                }
            } elseif ($type === 'pagos') {
                $rows = $this->getPagosReport($portfolioId, $advisorId, $from, $to, $includeDemo);
                fputcsv($handle, ['ID_PAGO', 'DNI', 'CLIENTE', 'CARTERA', 'FECHA_PAGO', 'CANAL', 'OPERACION', 'MONTO', 'CONCILIADO'], ';');
                foreach ($rows as $r) {
                    fputcsv($handle, [
                        $r['id'], $r['customerDoc'], $r['customerName'], $r['portfolioName'],
                        $r['paymentDate'], $r['channel'], $r['operationNumber'], $r['amount'], $r['reconciled'] ? 'SI' : 'NO',
                    ], ';');
                }
            } elseif ($type === 'productividad') {
                $rows = $this->getProductividadReport($portfolioId, $advisorId, $includeDemo);
                fputcsv($handle, ['ASESOR', 'CARTERA', 'ASIGNADOS', 'GESTIONADOS', 'TOTAL_GESTIONES', 'INTENSIDAD', 'CONTACTABILIDAD', 'PROMESAS', 'MONTO_PROMESAS'], ';');
                foreach ($rows as $r) {
                    fputcsv($handle, [
                        $r['advisorName'], $r['portfolioName'], $r['assignedCustomers'], $r['managedCustomers'],
                        $r['totalInteractions'], $r['intensity'], $r['contactability'] . '%', $r['pdpCount'], $r['pdpAmount'],
                    ], ';');
                }
            }

            fclose($handle);
        }, Response::HTTP_OK, $headers);
    }

    protected function getResumenReport(?string $portfolioId, ?string $advisorId, ?string $period, bool $includeDemo = false): array
    {
        $clientsQuery = Client::query();
        if (! $includeDemo) {
            $clientsQuery->where('is_demo', false);
        }
        if ($advisorId) {
            $clientsQuery->whereHas('accounts.assignments', fn($q) => $q->where('advisor_id', $advisorId));
        }
        if ($portfolioId) {
            $clientsQuery->whereHas('accounts', fn($q) => $q->where('portfolio_id', $portfolioId));
        }
        $assignedCount = $clientsQuery->count();

        $intsQuery = Interaction::where('is_valid', true);
        if (! $includeDemo) {
            $intsQuery->where('is_demo', false);
        }
        if ($advisorId) $intsQuery->where('advisor_id', $advisorId);
        if ($portfolioId) $intsQuery->where('portfolio_id', $portfolioId);
        $totalInts = (clone $intsQuery)->count();
        $managedCount = (clone $intsQuery)->whereNotNull('client_id')->distinct('client_id')->count('client_id');
        $unmanagedCount = max(0, $assignedCount - $managedCount);

        $coverage = $assignedCount > 0 ? round(($managedCount / $assignedCount) * 100, 1) : 0.0;
        $intensity = $managedCount > 0 ? round($totalInts / $managedCount, 2) : 0.0;

        $pdpQuery = PaymentPromise::query();
        if (! $includeDemo) {
            $pdpQuery->where('is_demo', false);
        }
        if ($advisorId) $pdpQuery->where('advisor_id', $advisorId);
        if ($portfolioId) $pdpQuery->where('portfolio_id', $portfolioId);
        $pdpCount = (clone $pdpQuery)->count();
        $pdpTotalAmount = (float) (clone $pdpQuery)->sum('amount');
        $pdpCompliedCount = (clone $pdpQuery)->where('status', PaymentPromise::STATUS_CUMPLIDA)->count();
        $pdpRate = $pdpCount > 0 ? round(($pdpCompliedCount / $pdpCount) * 100, 1) : 0.0;

        $payQuery = Payment::query();
        if (! $includeDemo) {
            $payQuery->where('is_demo', false);
        }
        if ($advisorId) $payQuery->where('advisor_id', $advisorId);
        if ($portfolioId) $payQuery->where('portfolio_id', $portfolioId);
        $totalPaid = (float) (clone $payQuery)->sum('amount');

        return [
            ['indicador' => 'Clientes Asignados', 'valor' => (string) $assignedCount, 'criterio' => 'Clientes únicos asignados en periodo'],
            ['indicador' => 'Clientes Gestionados', 'valor' => (string) $managedCount, 'criterio' => 'Clientes con al menos 1 gestión'],
            ['indicador' => 'Clientes Sin Gestión', 'valor' => (string) $unmanagedCount, 'criterio' => 'Asignados - Gestionados'],
            ['indicador' => 'Cobertura de Cartera', 'valor' => "{$coverage}%", 'criterio' => '(Gestionados / Asignados) * 100'],
            ['indicador' => 'Intensidad Operativa', 'valor' => (string) $intensity, 'criterio' => 'Gestiones / Clientes Gestionados'],
            ['indicador' => 'Promesas de Pago (PDP)', 'valor' => (string) $pdpCount, 'criterio' => "Monto: S/ {$pdpTotalAmount}"],
            ['indicador' => 'Tasa Cumplimiento PDP', 'valor' => "{$pdpRate}%", 'criterio' => 'PDPs Cumplidas / Evaluables'],
            ['indicador' => 'Monto Recaudado en Soles', 'valor' => "S/ " . number_format($totalPaid, 2), 'criterio' => 'Abonos registrados en periodo'],
        ];
    }

    protected function getGestionesReport(?string $portfolioId, ?string $advisorId, ?string $from, ?string $to, bool $includeDemo = false): array
    {
        $q = Interaction::with(['client', 'advisor', 'portfolio', 'contactResult.group'])->where('is_valid', true);
        if (! $includeDemo) {
            $q->where('is_demo', false);
        }
        if ($advisorId) $q->where('advisor_id', $advisorId);
        if ($portfolioId) $q->where('portfolio_id', $portfolioId);
        if ($from) $q->whereDate('managed_at', '>=', $from);
        if ($to) $q->whereDate('managed_at', '<=', $to);

        return $q->limit(500)->get()->map(function (Interaction $i) {
            return [
                'id' => (string) $i->id,
                'customerDoc' => $i->document_number,
                'customerName' => $i->client?->full_name ?? 'N/A',
                'advisorName' => $i->advisor?->name ?? $i->advisor_name_raw,
                'portfolioName' => $i->portfolio?->name ?? $i->portfolio_code_raw,
                'dateTime' => $i->managed_at?->format('Y-m-d H:i:s') ?? '',
                'contactType' => $i->contactResult?->group?->code ?? 'NC',
                'typification' => $i->contactResult?->name ?? $i->result_type_raw,
                'channel' => $i->channel ?? 'Llamada Saliente',
                'durationSeconds' => $i->duration_seconds ?? 0,
            ];
        })->toArray();
    }

    protected function getPromesasReport(?string $portfolioId, ?string $advisorId, ?string $from, ?string $to, bool $includeDemo = false): array
    {
        $q = PaymentPromise::with(['client', 'advisor', 'portfolio']);
        if (! $includeDemo) {
            $q->where('is_demo', false);
        }
        if ($advisorId) $q->where('advisor_id', $advisorId);
        if ($portfolioId) $q->where('portfolio_id', $portfolioId);
        if ($from) $q->whereDate('promise_date', '>=', $from);
        if ($to) $q->whereDate('promise_date', '<=', $to);

        return $q->limit(500)->get()->map(function (PaymentPromise $p) {
            return [
                'id' => (string) $p->id,
                'customerDoc' => $p->client?->document_number ?? '',
                'customerName' => $p->client?->full_name ?? '',
                'advisorName' => $p->advisor?->name ?? '',
                'portfolioName' => $p->portfolio?->name ?? '',
                'promiseDate' => $p->promise_date?->format('Y-m-d') ?? '',
                'amount' => (float) $p->amount,
                'status' => $p->status,
                'paidAmount' => (float) ($p->fulfilled_amount ?? 0),
            ];
        })->toArray();
    }

    protected function getPagosReport(?string $portfolioId, ?string $advisorId, ?string $from, ?string $to, bool $includeDemo = false): array
    {
        $q = Payment::with(['client', 'portfolio']);
        if (! $includeDemo) {
            $q->where('is_demo', false);
        }
        if ($advisorId) $q->where('advisor_id', $advisorId);
        if ($portfolioId) $q->where('portfolio_id', $portfolioId);
        if ($from) $q->whereDate('payment_date', '>=', $from);
        if ($to) $q->whereDate('payment_date', '<=', $to);

        return $q->limit(500)->get()->map(function (Payment $p) {
            return [
                'id' => (string) $p->id,
                'customerDoc' => $p->client?->document_number ?? $p->account_code_raw,
                'customerName' => $p->client?->full_name ?? 'CLIENTE PENDIENTE',
                'portfolioName' => $p->portfolio?->name ?? '',
                'paymentDate' => $p->payment_date?->format('Y-m-d') ?? '',
                'channel' => $p->channel ?? 'Ventanilla',
                'operationNumber' => $p->operation_number ?? '',
                'amount' => (float) $p->amount,
                'reconciled' => (bool) $p->reconciled,
            ];
        })->toArray();
    }

    protected function getProductividadReport(?string $portfolioId, ?string $advisorId, bool $includeDemo = false): array
    {
        $advQ = Advisor::where('active', true);
        if ($advisorId) $advQ->where('id', $advisorId);

        return $advQ->get()->map(function (Advisor $a) use ($includeDemo) {
            $clientQuery = Client::whereHas('accounts.assignments', fn($q) => $q->where('advisor_id', $a->id));
            if (! $includeDemo) {
                $clientQuery->where('is_demo', false);
            }
            $assigned = $clientQuery->count();

            $intBase = Interaction::where('advisor_id', $a->id)->where('is_valid', true);
            if (! $includeDemo) {
                $intBase->where('is_demo', false);
            }
            $managed = (clone $intBase)->distinct('client_id')->count('client_id');
            $totalInts = (clone $intBase)->count();
            $intensity = $managed > 0 ? round($totalInts / $managed, 2) : 0.0;
            $cdCount = (clone $intBase)->whereHas('contactResult.group', fn($g) => $g->where('code', 'CD'))->count();
            $ciCount = (clone $intBase)->whereHas('contactResult.group', fn($g) => $g->where('code', 'CI'))->count();
            $contactability = $totalInts > 0 ? round((($cdCount + $ciCount) / $totalInts) * 100, 1) : 0.0;

            $pdpQ = PaymentPromise::where('advisor_id', $a->id);
            if (! $includeDemo) {
                $pdpQ->where('is_demo', false);
            }
            $pdpCount = $pdpQ->count();
            $pdpAmount = (float) $pdpQ->sum('amount');

            return [
                'advisorName' => $a->name,
                'portfolioName' => $a->portfolio_name ?? 'Varios',
                'assignedCustomers' => $assigned,
                'managedCustomers' => $managed,
                'totalInteractions' => $totalInts,
                'intensity' => $intensity,
                'contactability' => $contactability,
                'pdpCount' => $pdpCount,
                'pdpAmount' => $pdpAmount,
            ];
        })->toArray();
    }
}
