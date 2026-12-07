<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\IntegrationAuditLog;
use App\Models\User;
use App\Services\BrevoMailService;
use App\Services\ILovePdfService;
use App\Services\IntegrationConfigService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class AdminIntegrationController extends Controller
{
    public function __construct(
        protected IntegrationConfigService $integrationConfig,
        protected ILovePdfService $iLovePdf,
        protected BrevoMailService $brevo
    ) {}

    public function index(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeAdmin($request)) {
            return $denied;
        }

        $this->integrationConfig->ensureDefaultsExist();

        $items = [];
        foreach (array_keys(IntegrationConfigService::PROVIDERS_META) as $provider) {
            $config = $this->integrationConfig->getConfig($provider);
            $items[] = $this->integrationConfig->formatSummary($config);
        }

        return response()->json([
            'data' => $items,
        ]);
    }

    public function show(string $provider, Request $request): JsonResponse
    {
        if ($denied = $this->authorizeAdmin($request)) {
            return $denied;
        }

        if (! $this->isAllowedProvider($provider)) {
            return response()->json(['message' => 'Proveedor de integración no encontrado.'], Response::HTTP_NOT_FOUND);
        }

        $config = $this->integrationConfig->getConfig($provider);

        return response()->json([
            'data' => $this->integrationConfig->formatSummary($config),
        ]);
    }

    public function update(string $provider, Request $request): JsonResponse
    {
        if ($denied = $this->authorizeAdmin($request)) {
            return $denied;
        }

        if (! $this->isAllowedProvider($provider)) {
            return response()->json(['message' => 'Proveedor de integración no encontrado.'], Response::HTTP_NOT_FOUND);
        }

        if ($this->integrationConfig->isLockedByServer($provider)) {
            return response()->json([
                'message' => 'Esta integración está administrada y bloqueada desde el servidor.',
            ], Response::HTTP_FORBIDDEN);
        }

        // Confirmación de contraseña obligatoria para integraciones externas con credenciales
        if (in_array($provider, ['ilovepdf', 'brevo'], true)) {
            if ($pwdError = $this->verifyCurrentPassword($request)) {
                return $pwdError;
            }
        }

        $credentials = [];
        $settings = [];
        $enabled = null;

        if ($provider === 'ilovepdf') {
            $validated = $request->validate([
                'public_key' => 'nullable|string|max:255',
                'secret_key' => 'nullable|string|max:255',
                'enabled' => 'nullable|boolean',
                'current_password' => 'required|string',
            ]);

            if (array_key_exists('public_key', $validated)) {
                $credentials['public_key'] = $validated['public_key'];
            }
            if (array_key_exists('secret_key', $validated)) {
                $credentials['secret_key'] = $validated['secret_key'];
            }
            $enabled = array_key_exists('enabled', $validated) ? (bool) $validated['enabled'] : null;
        } elseif ($provider === 'brevo') {
            $validated = $request->validate([
                'api_key' => 'nullable|string|max:255',
                'sender_name' => 'nullable|string|max:120',
                'sender_email' => 'nullable|email|max:160',
                'enabled' => 'nullable|boolean',
                'current_password' => 'required|string',
            ]);

            if (array_key_exists('api_key', $validated)) {
                $credentials['api_key'] = $validated['api_key'];
            }
            if (array_key_exists('sender_name', $validated) && $validated['sender_name'] !== null) {
                $settings['sender_name'] = trim($validated['sender_name']);
            }
            if (array_key_exists('sender_email', $validated) && $validated['sender_email'] !== null) {
                $settings['sender_email'] = trim($validated['sender_email']);
            }
            $enabled = array_key_exists('enabled', $validated) ? (bool) $validated['enabled'] : null;
        } elseif ($provider === 'alerts') {
            $validated = $request->validate([
                'enabled' => 'nullable|boolean',
                'enabled_categories' => 'nullable|array',
                'enabled_categories.*' => 'string|in:promesas,sincronizacion,importaciones,pagos,documentos',
                'enabled_priorities' => 'nullable|array',
                'enabled_priorities.*' => 'string|in:Crítica,Alta,Media,Informativa',
                'channels' => 'nullable|array',
                'channels.*' => 'string|in:interno,navegador,correo',
            ]);

            foreach (['enabled_categories', 'enabled_priorities', 'channels'] as $field) {
                if (array_key_exists($field, $validated)) {
                    $settings[$field] = array_values(array_unique($validated[$field] ?? []));
                }
            }
            $enabled = array_key_exists('enabled', $validated) ? (bool) $validated['enabled'] : null;
        }

        /** @var User $actor */
        $actor = $request->user();
        $updated = $this->integrationConfig->updateProvider($provider, $credentials, $settings, $enabled, $actor);

        return response()->json([
            'message' => 'Configuración guardada correctamente.',
            'data' => $this->integrationConfig->formatSummary($updated),
        ]);
    }

    public function updateStatus(string $provider, Request $request): JsonResponse
    {
        if ($denied = $this->authorizeAdmin($request)) {
            return $denied;
        }

        if (! $this->isAllowedProvider($provider)) {
            return response()->json(['message' => 'Proveedor de integración no encontrado.'], Response::HTTP_NOT_FOUND);
        }

        if ($this->integrationConfig->isLockedByServer($provider)) {
            return response()->json([
                'message' => 'Esta integración está administrada desde el servidor.',
            ], Response::HTTP_FORBIDDEN);
        }

        $validated = $request->validate([
            'enabled' => 'required|boolean',
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $updated = $this->integrationConfig->setEnabled($provider, (bool) $validated['enabled'], $actor);

        return response()->json([
            'message' => $updated->enabled ? 'Integración habilitada.' : 'Integración desactivada.',
            'data' => $this->integrationConfig->formatSummary($updated),
        ]);
    }

    public function test(string $provider, Request $request): JsonResponse
    {
        if ($denied = $this->authorizeAdmin($request)) {
            return $denied;
        }

        if (! $this->isAllowedProvider($provider)) {
            return response()->json(['message' => 'Proveedor de integración no encontrado.'], Response::HTTP_NOT_FOUND);
        }

        /** @var User $actor */
        $actor = $request->user();
        $config = $this->integrationConfig->getConfig($provider);

        if ($provider === 'ilovepdf') {
            $result = $this->iLovePdf->testAuthentication();
        } elseif ($provider === 'brevo') {
            $result = $this->brevo->testConnection();
        } else {
            $t0 = microtime(true);
            try {
                $count = DB::table('operational_alerts')->count();
                $result = [
                    'ok' => true,
                    'status_code' => 'CONNECTED',
                    'message' => "Motor de alertas operativo ({$count} alertas registradas).",
                    'duration_ms' => (int) round((microtime(true) - $t0) * 1000),
                ];
            } catch (Throwable) {
                $result = [
                    'ok' => false,
                    'status_code' => 'DATABASE_ERROR',
                    'message' => 'No se pudo consultar el motor de alertas.',
                    'duration_ms' => (int) round((microtime(true) - $t0) * 1000),
                ];
            }
        }

        $updated = $this->integrationConfig->recordCheckResult(
            $config,
            $result['ok'],
            $result['ok'] ? null : $result['status_code'],
            $actor,
            'test_connection',
            ['duration_ms' => $result['duration_ms']]
        );

        return response()->json([
            'ok' => $result['ok'],
            'statusCode' => $result['status_code'],
            'message' => $result['message'],
            'durationMs' => $result['duration_ms'],
            'integration' => $this->integrationConfig->formatSummary($updated),
        ], $result['ok'] ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function convertTestDocument(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeAdmin($request)) {
            return $denied;
        }

        /** @var User $actor */
        $actor = $request->user();
        $config = $this->integrationConfig->getConfig('ilovepdf');

        if (! $this->iLovePdf->isConfigured() || ! $this->integrationConfig->isProviderEnabled('ilovepdf')) {
            return response()->json([
                'ok' => false,
                'message' => 'Configure y habilite iLovePDF API antes de ejecutar una conversión de prueba.',
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        $t0 = microtime(true);
        $stamp = now('America/Lima')->format('Ymd_His');
        $docxRel = "documents/tests/test-ilovepdf-{$stamp}.docx";
        $pdfRel = "documents/tests/test-ilovepdf-{$stamp}.pdf";
        $docxAbs = Storage::disk('local')->path($docxRel);
        $pdfAbs = Storage::disk('local')->path($pdfRel);

        try {
            $dir = dirname($docxAbs);
            if (! is_dir($dir)) {
                mkdir($dir, 0775, true);
            }

            // Documento sintético sin datos personales ni de clientes reales
            $phpWord = new PhpWord();
            $section = $phpWord->addSection();
            $section->addText('ESCALL Control — Documento sintético de comprobación', ['bold' => true, 'size' => 14]);
            $section->addText('Generado para verificar la conversión DOCX a PDF mediante iLovePDF API.');
            $section->addText('Fecha de comprobación: '.now('America/Lima')->format('d/m/Y H:i:s'));

            $writer = IOFactory::createWriter($phpWord, 'Word2007');
            $writer->save($docxAbs);

            $conv = $this->iLovePdf->convertOfficeToPdf($docxAbs, $pdfRel);
            $ms = (int) round((microtime(true) - $t0) * 1000);
            $sizeBytes = Storage::disk('local')->exists($pdfRel) ? Storage::disk('local')->size($pdfRel) : 0;

            // Limpiar DOCX temporal; mantener evidencia PDF solo si es válida
            @unlink($docxAbs);

            $updated = $this->integrationConfig->recordCheckResult(
                $config,
                true,
                null,
                $actor,
                'convert_test_document',
                [
                    'duration_ms' => $ms,
                    'size_bytes' => $sizeBytes,
                    'task_id' => $conv['task_id'] ?? null,
                ]
            );

            return response()->json([
                'ok' => true,
                'message' => 'Documento sintético convertido correctamente a PDF.',
                'sizeBytes' => $sizeBytes,
                'durationMs' => $ms,
                'integration' => $this->integrationConfig->formatSummary($updated),
            ]);
        } catch (RuntimeException|Throwable $e) {
            @unlink($docxAbs);
            @unlink($pdfAbs);

            $ms = (int) round((microtime(true) - $t0) * 1000);
            $updated = $this->integrationConfig->recordCheckResult(
                $config,
                false,
                'CONVERSION_ERROR',
                $actor,
                'convert_test_document',
                ['duration_ms' => $ms]
            );

            return response()->json([
                'ok' => false,
                'message' => $e->getMessage() ?: 'Error durante la conversión de prueba con iLovePDF.',
                'durationMs' => $ms,
                'integration' => $this->integrationConfig->formatSummary($updated),
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    public function sendTestEmail(Request $request): JsonResponse
    {
        if ($denied = $this->authorizeAdmin($request)) {
            return $denied;
        }

        $validated = $request->validate([
            'recipient_email' => 'required|email|max:160',
        ]);

        /** @var User $actor */
        $actor = $request->user();
        $config = $this->integrationConfig->getConfig('brevo');
        $result = $this->brevo->sendTestEmail($validated['recipient_email']);

        $domain = substr(strrchr($validated['recipient_email'], '@') ?: '', 1);

        $updated = $this->integrationConfig->recordCheckResult(
            $config,
            $result['ok'],
            $result['ok'] ? null : $result['status_code'],
            $actor,
            'send_test_email',
            [
                'recipient_domain' => $domain,
                'message_id' => $result['message_id'],
            ]
        );

        return response()->json([
            'ok' => $result['ok'],
            'statusCode' => $result['status_code'],
            'message' => $result['message'],
            'messageId' => $result['message_id'],
            'integration' => $this->integrationConfig->formatSummary($updated),
        ], $result['ok'] ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    public function audit(string $provider, Request $request): JsonResponse
    {
        if ($denied = $this->authorizeAdmin($request)) {
            return $denied;
        }

        if (! $this->isAllowedProvider($provider)) {
            return response()->json(['message' => 'Proveedor de integración no encontrado.'], Response::HTTP_NOT_FOUND);
        }

        $config = $this->integrationConfig->getConfig($provider);

        $logs = IntegrationAuditLog::with('user')
            ->where('integration_id', $config->id)
            ->orderByDesc('created_at')
            ->limit(30)
            ->get()
            ->map(function (IntegrationAuditLog $log) {
                return [
                    'id' => (string) $log->id,
                    'action' => $log->action,
                    'actionLabel' => $this->mapActionLabel($log->action),
                    'result' => $log->result,
                    'userName' => $log->user?->name ?? 'Sistema',
                    'metadata' => $log->metadata ?? [],
                    'createdAt' => $log->created_at?->timezone('America/Lima')->format('d/m/Y H:i:s'),
                ];
            });

        return response()->json([
            'data' => $logs,
        ]);
    }

    public function deleteCredentials(string $provider, Request $request): JsonResponse
    {
        if ($denied = $this->authorizeAdmin($request)) {
            return $denied;
        }

        if (! $this->isAllowedProvider($provider)) {
            return response()->json(['message' => 'Proveedor de integración no encontrado.'], Response::HTTP_NOT_FOUND);
        }

        if ($this->integrationConfig->isLockedByServer($provider)) {
            return response()->json([
                'message' => 'No se pueden eliminar credenciales administradas desde el servidor.',
            ], Response::HTTP_FORBIDDEN);
        }

        if ($pwdError = $this->verifyCurrentPassword($request)) {
            return $pwdError;
        }

        /** @var User $actor */
        $actor = $request->user();
        $updated = $this->integrationConfig->deleteCredentials($provider, $actor);

        return response()->json([
            'message' => 'Credenciales eliminadas correctamente.',
            'data' => $this->integrationConfig->formatSummary($updated),
        ]);
    }

    protected function authorizeAdmin(Request $request): ?JsonResponse
    {
        $user = $request->user();
        if (! $user || ! $user->active || ! $user->isAdmin()) {
            return response()->json([
                'message' => 'Acceso denegado. Solo un administrador activo puede gestionar integraciones.',
            ], Response::HTTP_FORBIDDEN);
        }

        return null;
    }

    protected function verifyCurrentPassword(Request $request): ?JsonResponse
    {
        $password = (string) $request->input('current_password', '');
        if ($password === '' || ! Hash::check($password, (string) $request->user()->password)) {
            return response()->json([
                'message' => 'La contraseña actual es incorrecta o no fue proporcionada.',
                'errors' => [
                    'current_password' => ['Debe confirmar su contraseña actual para realizar esta operación.'],
                ],
            ], Response::HTTP_UNPROCESSABLE_ENTITY);
        }

        return null;
    }

    protected function isAllowedProvider(string $provider): bool
    {
        return array_key_exists($provider, IntegrationConfigService::PROVIDERS_META);
    }

    protected function mapActionLabel(string $action): string
    {
        return match ($action) {
            'update_config' => 'Actualización de configuración',
            'enable' => 'Habilitación de integración',
            'disable' => 'Desactivación de integración',
            'test_connection' => 'Comprobación de conexión',
            'convert_test_document' => 'Conversión de documento de prueba',
            'send_test_email' => 'Envío de correo de comprobación',
            'delete_credentials' => 'Eliminación de credenciales',
            default => $action,
        };
    }
}
