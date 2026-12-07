<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\DocumentConversionLog;
use App\Models\DocumentTemplate;
use App\Models\DocumentTemplateVariable;
use App\Models\DocumentTemplateVersion;
use App\Models\GeneratedDocument;
use App\Models\UserNotification;
use App\Services\AdvisorScopeGuard;
use App\Services\DocumentGeneratorService;
use App\Services\ILovePdfService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class DocumentController extends Controller
{
    public function __construct(
        protected DocumentGeneratorService $generator,
        protected ILovePdfService $iLovePdf
    ) {}

    public function listTemplates(Request $request): JsonResponse
    {
        $templates = DocumentTemplate::with(['responsibleUser', 'versions.author', 'variables'])
            ->orderByDesc('updated_at')
            ->get()
            ->map(fn (DocumentTemplate $t) => $this->formatTemplate($t));

        return response()->json(['data' => $templates]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        if (! $request->user()->isAdmin() && ! $request->user()->isSupervisor()) {
            return response()->json(['message' => 'Acceso restringido a Administración/Supervisión.'], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'code' => 'required|string|max:60|unique:document_templates,code',
            'name' => 'required|string|max:160',
            'description' => 'nullable|string',
            'documentType' => 'required|string|max:100',
            'file' => 'nullable|file|mimes:docx|max:5120',
        ]);

        $storagePath = null;
        $fileName = strtolower($validated['code']).'_v1.0.docx';
        $detectedVars = ['${cliente_nombre}', '${cliente_dni}', '${fecha_generacion}'];

        if ($request->hasFile('file')) {
            $uploaded = $request->file('file');
            $fileName = $uploaded->getClientOriginalName();
            $storagePath = $uploaded->store('documents/templates', 'local');
            $extracted = $this->generator->extractVariables(Storage::disk('local')->path($storagePath));
            if (! empty($extracted)) {
                $detectedVars = $extracted;
            }
        }

        $template = DocumentTemplate::create([
            'code' => $validated['code'],
            'name' => $validated['name'],
            'description' => $validated['description'] ?? '',
            'document_type' => $validated['documentType'],
            'file_name' => $fileName,
            'storage_path' => $storagePath,
            'current_version' => '1.0',
            'active' => true,
            'responsible_user_id' => $request->user()->id,
        ]);

        DocumentTemplateVersion::create([
            'document_template_id' => $template->id,
            'version' => '1.0',
            'file_name' => $fileName,
            'storage_path' => $storagePath,
            'notes' => 'Carga inicial.',
            'author_user_id' => $request->user()->id,
        ]);

        foreach ($detectedVars as $varKey) {
            DocumentTemplateVariable::firstOrCreate([
                'document_template_id' => $template->id,
                'variable_key' => $varKey,
            ], [
                'is_authorized' => true,
            ]);
        }

        return response()->json([
            'data' => $this->formatTemplate($template->load(['responsibleUser', 'versions.author', 'variables'])),
        ], Response::HTTP_CREATED);
    }

    public function updateTemplate(int $id, Request $request): JsonResponse
    {
        if (! $request->user()->isAdmin() && ! $request->user()->isSupervisor()) {
            return response()->json(['message' => 'Acceso restringido.'], Response::HTTP_FORBIDDEN);
        }

        $template = DocumentTemplate::findOrFail($id);
        $validated = $request->validate([
            'name' => 'sometimes|string|max:160',
            'description' => 'nullable|string',
            'documentType' => 'sometimes|string|max:100',
            'active' => 'sometimes|boolean',
        ]);

        $template->update(array_filter([
            'name' => $validated['name'] ?? null,
            'description' => $validated['description'] ?? null,
            'document_type' => $validated['documentType'] ?? null,
            'active' => array_key_exists('active', $validated) ? $validated['active'] : null,
            'responsible_user_id' => $request->user()->id,
        ], static fn ($v) => $v !== null));

        return response()->json([
            'data' => $this->formatTemplate($template->load(['responsibleUser', 'versions.author', 'variables'])),
        ]);
    }

    public function templateVersions(int $id): JsonResponse
    {
        $template = DocumentTemplate::with('versions.author')->findOrFail($id);

        return response()->json([
            'data' => $template->versions->map(fn (DocumentTemplateVersion $v) => [
                'version' => $v->version,
                'updatedAt' => $v->created_at?->toDateString(),
                'author' => $v->author?->name ?? 'Sistema',
                'notes' => $v->notes ?? '',
                'fileName' => $v->file_name,
            ]),
        ]);
    }

    public function preview(Request $request): JsonResponse
    {
        if ($denied = AdvisorScopeGuard::denyIfUnauthorized($request->user())) {
            return $denied;
        }

        $validated = $request->validate([
            'templateId' => 'required|integer|exists:document_templates,id',
            'clientId' => 'nullable|integer|exists:clients,id',
        ]);

        $template = DocumentTemplate::findOrFail($validated['templateId']);
        $client = isset($validated['clientId']) ? Client::with('accounts.portfolio', 'payments')->find($validated['clientId']) : null;
        $vars = $this->buildAuthorizedVariables($client, $request->user()->name);

        return response()->json([
            'data' => [
                'templateCode' => $template->code,
                'templateName' => $template->name,
                'variables' => $vars,
                'ilovepdfConfigured' => $this->iLovePdf->isConfigured(),
            ],
        ]);
    }

    public function generate(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'templateId' => 'required|integer|exists:document_templates,id',
            'clientId' => 'nullable|integer|exists:clients,id',
            'format' => 'sometimes|in:DOCX,PDF',
        ]);

        $template = DocumentTemplate::findOrFail($validated['templateId']);
        $format = $validated['format'] ?? 'DOCX';

        if ($denied = AdvisorScopeGuard::denyIfUnauthorized($request->user())) {
            return $denied;
        }

        if ($format === 'PDF'
            && (config('escall.data_source') === 'production_readonly' || app()->environment('production'))
            && ! config('escall.allow_external_pii_transfer', false)
        ) {
            return response()->json([
                'message' => 'El envío de documentos con información personal o financiera a iLovePDF está bloqueado hasta contar con autorización empresarial expresa (ESCALL_ALLOW_EXTERNAL_PII_TRANSFER).',
            ], Response::HTTP_FORBIDDEN);
        }
        $client = isset($validated['clientId'])
            ? Client::with('accounts.portfolio', 'accounts.assignments.advisor', 'payments')->find($validated['clientId'])
            : null;

        $vars = $this->buildAuthorizedVariables($client, $request->user()->name);
        $code = 'DOC-'.now('America/Lima')->format('Y').'-'.str_pad((string) (GeneratedDocument::count() + 1), 4, '0', STR_PAD_LEFT);

        $docxRelativePath = $this->generator->generateDocx($template, $code, $vars);

        $generated = GeneratedDocument::create([
            'code' => $code,
            'document_template_id' => $template->id,
            'template_name' => $template->name,
            'template_version' => $template->current_version,
            'document_type' => $template->document_type,
            'client_id' => $client?->id,
            'operation_code' => $client?->accounts->first()?->account_number,
            'generated_by_user_id' => $request->user()->id,
            'format' => $format,
            'engine' => $format === 'PDF' ? 'iLovePDF API' : 'PHPWord',
            'status' => $format === 'PDF' ? 'Convirtiendo a PDF' : 'Completado',
            'storage_path' => $docxRelativePath,
            'variables_payload' => $vars,
        ]);

        if ($format === 'PDF') {
            $pdfRelativePath = "documents/generated/{$code}.pdf";
            try {
                $res = $this->iLovePdf->convertOfficeToPdf(
                    Storage::disk('local')->path($docxRelativePath),
                    $pdfRelativePath
                );
                $generated->update([
                    'status' => 'Completado',
                    'storage_path' => $res['storage_path'],
                ]);
                DocumentConversionLog::create([
                    'generated_document_id' => $generated->id,
                    'provider' => 'ilovepdf',
                    'status' => 'Completado',
                    'external_task_id' => $res['task_id'],
                    'duration_ms' => $res['duration_ms'],
                    'message' => 'Conversión Office a PDF completada.',
                ]);
            } catch (Throwable $e) {
                $generated->update([
                    'status' => 'Error',
                    'error_message' => $e->getMessage(),
                ]);
                DocumentConversionLog::create([
                    'generated_document_id' => $generated->id,
                    'provider' => 'ilovepdf',
                    'status' => 'Error',
                    'message' => $e->getMessage(),
                ]);

                return response()->json([
                    'message' => $e->getMessage(),
                    'data' => $this->formatDocument($generated->load(['client', 'generatedBy'])),
                ], Response::HTTP_SERVICE_UNAVAILABLE);
            }
        }

        UserNotification::create([
            'user_id' => $request->user()->id,
            'category' => 'document',
            'category_label' => 'Documentos',
            'title' => "Documento {$code} generado",
            'message' => "{$template->name} ({$format}) disponible para descarga.",
            'related_path' => '/historial-documental',
        ]);

        return response()->json([
            'data' => $this->formatDocument($generated->load(['client', 'generatedBy'])),
        ], Response::HTTP_CREATED);
    }

    public function listDocuments(Request $request): JsonResponse
    {
        if ($denied = AdvisorScopeGuard::denyIfUnauthorized($request->user())) {
            return $denied;
        }

        $query = GeneratedDocument::with(['client', 'generatedBy'])->orderByDesc('created_at');
        if ($request->user()->isAdvisor()) {
            $query->where('generated_by_user_id', $request->user()->id);
        }

        return response()->json([
            'data' => $query->limit(100)->get()->map(fn (GeneratedDocument $d) => $this->formatDocument($d)),
        ]);
    }

    public function status(int $id, Request $request): JsonResponse
    {
        if ($denied = AdvisorScopeGuard::denyIfUnauthorized($request->user())) {
            return $denied;
        }

        $doc = GeneratedDocument::with(['client', 'generatedBy', 'conversionLogs'])->findOrFail($id);

        return response()->json(['data' => $this->formatDocument($doc)]);
    }

    public function download(int $id, Request $request)
    {
        if ($denied = AdvisorScopeGuard::denyIfUnauthorized($request->user())) {
            return $denied;
        }

        $doc = GeneratedDocument::findOrFail($id);
        if ($request->user()->isAdvisor() && $doc->generated_by_user_id !== $request->user()->id) {
            return response()->json(['message' => 'Acceso denegado.'], Response::HTTP_FORBIDDEN);
        }

        if (! $doc->storage_path || ! Storage::disk('local')->exists($doc->storage_path)) {
            return response()->json(['message' => 'Archivo no disponible en almacenamiento privado.'], Response::HTTP_NOT_FOUND);
        }

        $ext = strtolower($doc->format);

        return Storage::disk('local')->download($doc->storage_path, "{$doc->code}.{$ext}");
    }

    protected function buildAuthorizedVariables(?Client $client, string $generatorName): array
    {
        $firstAcc = $client?->accounts->first();
        $firstPay = $client?->payments->first();
        $advisor = $firstAcc?->assignments->first()?->advisor;

        return [
            '${cliente_nombre}' => $client?->full_name ?? 'Sin información',
            '${cliente_dni}' => $client?->document_number ?? 'Sin información',
            '${operacion}' => $firstAcc?->account_number ?? 'Sin información',
            '${cartera}' => $firstAcc?->portfolio?->name ?? 'Sin información',
            '${asesor}' => $advisor?->name ?? 'Sin información',
            '${saldo_pendiente}' => $firstAcc ? 'S/ '.number_format((float) ($firstAcc->pending_balance ?? $firstAcc->total_debt), 2) : 'Sin información',
            '${monto_pagado}' => $firstPay ? 'S/ '.number_format((float) $firstPay->amount, 2) : 'Sin información',
            '${fecha_pago}' => $firstPay?->payment_date?->format('d/m/Y') ?? 'Sin información',
            '${fecha_generacion}' => now('America/Lima')->format('d/m/Y H:i'),
            '${usuario_generador}' => $generatorName,
        ];
    }

    protected function formatTemplate(DocumentTemplate $t): array
    {
        return [
            'id' => (string) $t->id,
            'code' => $t->code,
            'name' => $t->name,
            'description' => $t->description ?? '',
            'documentType' => $t->document_type,
            'fileName' => $t->file_name,
            'version' => $t->current_version,
            'createdAt' => $t->created_at?->toDateString(),
            'updatedAt' => $t->updated_at?->toDateString(),
            'responsibleUser' => $t->responsibleUser?->name ?? 'Sistema',
            'status' => $t->active ? 'Activa' : 'Inactiva',
            'detectedVariables' => $t->variables->pluck('variable_key')->values()->all(),
            'versions' => $t->versions->map(fn (DocumentTemplateVersion $v) => [
                'version' => $v->version,
                'updatedAt' => $v->created_at?->toDateString(),
                'author' => $v->author?->name ?? 'Sistema',
                'notes' => $v->notes ?? '',
                'fileName' => $v->file_name,
            ])->values()->all(),
        ];
    }

    protected function formatDocument(GeneratedDocument $d): array
    {
        return [
            'id' => (string) $d->id,
            'code' => $d->code,
            'documentType' => $d->document_type,
            'templateId' => (string) ($d->document_template_id ?? ''),
            'templateName' => $d->template_name,
            'templateVersion' => $d->template_version,
            'generatedBy' => $d->generatedBy?->name ?? 'Sistema',
            'createdAt' => $d->created_at?->timezone('America/Lima')->format('Y-m-d H:i') ?? '',
            'format' => $d->format,
            'engine' => $d->engine,
            'status' => $d->status,
            'clientId' => $d->client_id ? (string) $d->client_id : null,
            'clientName' => $d->client?->full_name,
            'operationCode' => $d->operation_code,
            'errorMessage' => $d->error_message,
            'variablesPayload' => $d->variables_payload ?? [],
        ];
    }
}
