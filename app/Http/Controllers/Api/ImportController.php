<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\FileImport;
use App\Models\FileImportObservation;
use App\Services\ImportService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImportController extends Controller
{
    public function __construct(
        protected ImportService $importService
    ) {}

    /**
     * Importación masiva de asignaciones (cartera / clientes).
     */
    public function importAssignments(Request $request): JsonResponse
    {
        if ((config('escall.data_source') === 'production_readonly' || app()->environment('production')) && ! config('escall.allow_operational_writes', false)) {
            return response()->json([
                'message' => 'La importación de asignaciones está deshabilitada en modo productivo hasta autorización expresa.',
            ], Response::HTTP_FORBIDDEN);
        }
        $user = $request->user();
        if ($user->isAdvisor()) {
            return response()->json(['message' => 'Los asesores no tienen permisos para importar archivos.'], Response::HTTP_FORBIDDEN);
        }

        $request->validate([
            'file' => 'nullable|file',
            'content' => 'nullable|string',
            'period' => 'required|string|size:6',
            'portfolio' => 'nullable|string',
            'portfolio_id' => 'nullable|string',
        ]);

        $period = $request->input('period');
        $portfolioInput = $request->input('portfolio') ?? $request->input('portfolio_id');
        $fileName = 'asignaciones_' . $period . '_' . time() . '.csv';

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $fileName = $file->getClientOriginalName();
            $import = $this->importService->processAssignments($file, $fileName, $period, $portfolioInput, $user);
        } elseif ($request->filled('content')) {
            $content = $request->input('content');
            $fileName = $request->input('file_name', $fileName);
            $import = $this->importService->processAssignments($content, $fileName, $period, $portfolioInput, $user);
        } else {
            return response()->json(['message' => 'Debe adjuntar un archivo o contenido de texto CSV.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'IMPORT_ASSIGNMENTS',
            'entity_type' => FileImport::class,
            'entity_id' => $import->id,
            'new_values' => [
                'period' => $period,
                'total_rows' => $import->total_rows,
                'valid_rows' => $import->valid_rows,
                'observed_rows' => $import->observed_rows,
            ],
        ]);

        return response()->json([
            'message' => 'Procesamiento de asignaciones completado.',
            'data' => [
                'id' => (string) $import->id,
                'fileName' => $import->file_name,
                'period' => $import->period,
                'totalRows' => $import->total_rows,
                'validRows' => $import->valid_rows,
                'observedRows' => $import->observed_rows,
                'status' => $import->status,
            ],
        ]);
    }

    /**
     * Importación masiva de pagos bancarios.
     */
    public function importPayments(Request $request): JsonResponse
    {
        if ((config('escall.data_source') === 'production_readonly' || app()->environment('production')) && ! config('escall.allow_operational_writes', false)) {
            return response()->json([
                'message' => 'La importación de pagos está deshabilitada en modo productivo hasta autorización expresa.',
            ], Response::HTTP_FORBIDDEN);
        }
        $user = $request->user();
        if ($user->isAdvisor()) {
            return response()->json(['message' => 'Los asesores no tienen permisos para importar archivos.'], Response::HTTP_FORBIDDEN);
        }

        $request->validate([
            'file' => 'nullable|file',
            'content' => 'nullable|string',
            'period' => 'required|string|size:6',
        ]);

        $period = $request->input('period');
        $fileName = 'pagos_' . $period . '_' . time() . '.csv';

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $fileName = $file->getClientOriginalName();
            $import = $this->importService->processPayments($file, $fileName, $period, $user);
        } elseif ($request->filled('content')) {
            $content = $request->input('content');
            $fileName = $request->input('file_name', $fileName);
            $import = $this->importService->processPayments($content, $fileName, $period, $user);
        } else {
            return response()->json(['message' => 'Debe adjuntar un archivo o contenido de texto CSV.'], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        AuditLog::create([
            'user_id' => $user->id,
            'action' => 'IMPORT_PAYMENTS',
            'entity_type' => FileImport::class,
            'entity_id' => $import->id,
            'new_values' => [
                'period' => $period,
                'total_rows' => $import->total_rows,
                'valid_rows' => $import->valid_rows,
                'observed_rows' => $import->observed_rows,
            ],
        ]);

        return response()->json([
            'message' => 'Procesamiento de pagos bancarios completado.',
            'data' => [
                'id' => (string) $import->id,
                'fileName' => $import->file_name,
                'period' => $import->period,
                'totalRows' => $import->total_rows,
                'validRows' => $import->valid_rows,
                'observedRows' => $import->observed_rows,
                'status' => $import->status,
            ],
        ]);
    }

    /**
     * Historial de lotes de importación.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isAdvisor()) {
            return response()->json(['message' => 'Acceso denegado a historial de importaciones.'], Response::HTTP_FORBIDDEN);
        }

        $query = FileImport::with('importedBy')->orderBy('created_at', 'desc');

        if ($type = $request->query('file_type')) {
            $query->where('file_type', $type);
        }
        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }
        if ($period = $request->query('period')) {
            $query->where('period', $period);
        }

        $perPage = min((int) $request->query('per_page', 15), 100);
        $paginated = $query->paginate($perPage);

        $items = $paginated->getCollection()->map(function (FileImport $i) {
            return [
                'id' => (string) $i->id,
                'fileName' => $i->file_name,
                'fileType' => $i->file_type,
                'period' => $i->period,
                'totalRows' => $i->total_rows,
                'validRows' => $i->valid_rows,
                'observedRows' => $i->observed_rows,
                'status' => $i->status,
                'importedAt' => $i->created_at->toIso8601String(),
                'importedBy' => $i->importedBy?->name ?? 'Sistema',
            ];
        });

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'last_page' => $paginated->lastPage(),
            ],
        ]);
    }

    /**
     * Detalle de un lote de importación.
     */
    public function show(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isAdvisor()) {
            return response()->json(['message' => 'Acceso denegado.'], Response::HTTP_FORBIDDEN);
        }

        $import = FileImport::with(['importedBy', 'observations'])->find($id);
        if (! $import) {
            return response()->json(['message' => 'Lote no encontrado.'], Response::HTTP_NOT_FOUND);
        }

        return response()->json([
            'data' => [
                'id' => (string) $import->id,
                'fileName' => $import->file_name,
                'fileType' => $import->file_type,
                'fileHash' => $import->file_hash,
                'period' => $import->period,
                'totalRows' => $import->total_rows,
                'validRows' => $import->valid_rows,
                'observedRows' => $import->observed_rows,
                'status' => $import->status,
                'importedAt' => $import->created_at->toIso8601String(),
                'importedBy' => $import->importedBy?->name ?? 'Sistema',
                'errorMessage' => $import->error_message,
                'observationsCount' => $import->observations->count(),
            ],
        ]);
    }

    /**
     * Listado paginado de observaciones de un lote.
     */
    public function observations(int $id, Request $request): JsonResponse
    {
        $user = $request->user();
        if ($user->isAdvisor()) {
            return response()->json(['message' => 'Acceso denegado.'], Response::HTTP_FORBIDDEN);
        }

        $import = FileImport::findOrFail($id);
        $query = $import->observations()->orderBy('row_number', 'asc');

        if ($severity = $request->query('severity')) {
            $query->where('severity', $severity);
        }

        $perPage = min((int) $request->query('per_page', 50), 200);
        $paginated = $query->paginate($perPage);

        $items = $paginated->getCollection()->map(function (FileImportObservation $o) {
            return [
                'id' => $o->id,
                'rowNumber' => $o->row_number,
                'columnName' => $o->column_name,
                'receivedValue' => $o->received_value,
                'severity' => $o->severity,
                'issueMessage' => $o->issue_message,
            ];
        });

        return response()->json([
            'data' => $items,
            'meta' => [
                'current_page' => $paginated->currentPage(),
                'per_page' => $paginated->perPage(),
                'total' => $paginated->total(),
                'last_page' => $paginated->lastPage(),
            ],
        ]);
    }

    /**
     * Exporta las observaciones en formato CSV.
     */
    public function exportObservations(int $id, Request $request): StreamedResponse|JsonResponse
    {
        $user = $request->user();
        if ($user->isAdvisor()) {
            return response()->json(['message' => 'Acceso denegado.'], Response::HTTP_FORBIDDEN);
        }

        $import = FileImport::findOrFail($id);
        $observations = $import->observations()->orderBy('row_number', 'asc')->get();

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"observaciones_lote_{$import->id}_{$import->period}.csv\"",
        ];

        return response()->stream(function () use ($observations) {
            $handle = fopen('php://output', 'w');
            fprintf($handle, chr(0xEF).chr(0xBB).chr(0xBF)); // UTF-8 BOM
            fputcsv($handle, ['Fila', 'Columna', 'Valor Recibido', 'Severidad', 'Detalle de Incidencia'], ';');

            foreach ($observations as $obs) {
                fputcsv($handle, [
                    $obs->row_number,
                    $obs->column_name ?? 'N/A',
                    $obs->received_value ?? '',
                    $obs->severity,
                    $obs->issue_message,
                ], ';');
            }

            fclose($handle);
        }, Response::HTTP_OK, $headers);
    }

    /**
     * Descarga la plantilla oficial en CSV con UTF-8 BOM.
     */
    public function downloadTemplate(string $type): Response
    {
        if ($type === 'asignaciones') {
            $content = ImportService::getOfficialAssignmentTemplateCsv();
            $filename = 'plantilla_asignaciones_oficial_24col.csv';
        } elseif ($type === 'pagos') {
            $content = "\xEF\xBB\xBFCODIGO,ASESORES,FECHA,MONTO,OPERACIÓN\r\n27834618-TRUJILLO,ASESOR DEMO,2026-11-01,150.00,OP-100293\r\n";
            $filename = 'plantilla_pagos_oficial.csv';
        } else {
            return response()->json(['message' => 'Tipo de plantilla no soportado.'], Response::HTTP_NOT_FOUND);
        }

        return response($content, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }
}
