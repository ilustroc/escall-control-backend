<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Adaptador REST endurecido para iLovePDF API v1 (https://developer.ilovepdf.com/).
 * Resuelve credenciales dinámicamente mediante IntegrationConfigService (híbrido servidor/BD cifrada).
 */
class ILovePdfService
{
    public function __construct(
        protected IntegrationConfigService $integrationConfig
    ) {}

    public function isConfigured(): bool
    {
        return $this->integrationConfig->hasAllRequiredCredentials('ilovepdf');
    }

    public function isValidILovePdfServer(string $server): bool
    {
        $clean = strtolower(trim($server));

        return (bool) preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*\.ilovepdf\.com$/', $clean);
    }

    /**
     * Comprueba únicamente la autenticación contra POST /v1/auth sin consumir créditos de conversión.
     *
     * @return array{ok: bool, status_code: string, message: string, duration_ms: int}
     */
    public function testAuthentication(): array
    {
        if (! $this->isConfigured()) {
            return [
                'ok' => false,
                'status_code' => 'UNCONFIGURED',
                'message' => 'iLovePDF API no cuenta con credenciales configuradas.',
                'duration_ms' => 0,
            ];
        }

        if (! $this->integrationConfig->isProviderEnabled('ilovepdf')) {
            return [
                'ok' => false,
                'status_code' => 'DISABLED',
                'message' => 'La integración iLovePDF se encuentra desactivada.',
                'duration_ms' => 0,
            ];
        }

        $publicKey = (string) $this->integrationConfig->resolveCredential('ilovepdf', 'public_key');
        $authUrl = (string) config('services.ilovepdf.auth_url', 'https://api.ilovepdf.com/v1/auth');
        $timeout = min(20, (int) config('services.ilovepdf.timeout', 45));
        $t0 = microtime(true);

        try {
            $resp = Http::timeout($timeout)->acceptJson()->post($authUrl, [
                'public_key' => $publicKey,
            ]);
            $ms = (int) round((microtime(true) - $t0) * 1000);

            if ($resp->status() === 429) {
                return [
                    'ok' => false,
                    'status_code' => 'RATE_LIMITED',
                    'message' => 'Límite de solicitudes de iLovePDF alcanzado (HTTP 429).',
                    'duration_ms' => $ms,
                ];
            }

            if ($resp->status() === 401 || $resp->status() === 403) {
                return [
                    'ok' => false,
                    'status_code' => 'INVALID_CREDENTIALS',
                    'message' => 'Credenciales rechazadas por iLovePDF API.',
                    'duration_ms' => $ms,
                ];
            }

            if (! $resp->successful() || ! is_string($resp->json('token'))) {
                return [
                    'ok' => false,
                    'status_code' => 'HTTP_'.$resp->status(),
                    'message' => 'Respuesta inesperada de iLovePDF API (HTTP '.$resp->status().').',
                    'duration_ms' => $ms,
                ];
            }

            return [
                'ok' => true,
                'status_code' => 'AUTHENTICATED',
                'message' => 'Autenticación verificada correctamente con iLovePDF API.',
                'duration_ms' => $ms,
            ];
        } catch (\Throwable) {
            return [
                'ok' => false,
                'status_code' => 'CONNECTION_ERROR',
                'message' => 'No se pudo conectar con iLovePDF API (error de red o tiempo de espera).',
                'duration_ms' => (int) round((microtime(true) - $t0) * 1000),
            ];
        }
    }

    /**
     * Convierte un archivo DOCX en almacenamiento privado a PDF mediante el flujo oficial:
     * auth -> start(officepdf) -> upload -> process -> download.
     *
     * @return array{storage_path: string, task_id: string, duration_ms: int}
     */
    public function convertOfficeToPdf(string $docxFullPath, string $outputStoragePath): array
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('iLovePDF API sin configurar.');
        }

        if (! $this->integrationConfig->isProviderEnabled('ilovepdf')) {
            throw new RuntimeException('La integración iLovePDF se encuentra desactivada.');
        }

        if (! file_exists($docxFullPath) || ! is_readable($docxFullPath)) {
            throw new RuntimeException('El documento DOCX de origen no está disponible en almacenamiento privado.');
        }

        $maxBytes = (int) config('services.ilovepdf.max_file_bytes', 15 * 1024 * 1024);
        $fileSize = filesize($docxFullPath);
        if ($fileSize === false || $fileSize <= 0 || $fileSize > $maxBytes) {
            throw new RuntimeException('El tamaño del archivo DOCX excede el límite permitido para conversión.');
        }

        $lockKey = 'ilovepdf:convert:'.sha1($docxFullPath.'|'.$outputStoragePath);
        $lock = Cache::lock($lockKey, 90);

        if (! $lock->get()) {
            throw new RuntimeException('Ya existe una conversión en curso para este documento.');
        }

        $publicKey = (string) $this->integrationConfig->resolveCredential('ilovepdf', 'public_key');
        $timeout = (int) config('services.ilovepdf.timeout', 45);
        $startTime = microtime(true);

        try {
            $authUrl = (string) config('services.ilovepdf.auth_url', 'https://api.ilovepdf.com/v1/auth');
            $authResp = Http::timeout(min(20, $timeout))->acceptJson()->post($authUrl, [
                'public_key' => $publicKey,
            ]);

            if ($authResp->status() === 429) {
                throw new RuntimeException('Límite de peticiones de iLovePDF alcanzado (HTTP 429).');
            }
            if (! $authResp->successful() || ! is_string($authResp->json('token'))) {
                throw new RuntimeException('Autenticación rechazada por iLovePDF API (HTTP '.$authResp->status().').');
            }
            $token = (string) $authResp->json('token');

            $startUrl = (string) config('services.ilovepdf.start_url', 'https://api.ilovepdf.com/v1/start/officepdf');
            $startResp = Http::withToken($token)->timeout(min(20, $timeout))->acceptJson()->get($startUrl);
            if (! $startResp->successful()) {
                throw new RuntimeException('No se pudo iniciar la tarea officepdf en iLovePDF (HTTP '.$startResp->status().').');
            }

            $server = (string) $startResp->json('server', '');
            $taskId = (string) $startResp->json('task', '');
            if ($taskId === '' || ! $this->isValidILovePdfServer($server)) {
                throw new RuntimeException('El servidor de conversión devuelto por iLovePDF no pasó la validación de seguridad.');
            }

            $uploadResp = Http::withToken($token)
                ->timeout($timeout)
                ->acceptJson()
                ->attach('file', (string) file_get_contents($docxFullPath), basename($docxFullPath))
                ->post("https://{$server}/v1/upload", ['task' => $taskId]);

            if (! $uploadResp->successful() || ! is_string($uploadResp->json('server_filename'))) {
                throw new RuntimeException('Error al cargar el archivo DOCX a iLovePDF (HTTP '.$uploadResp->status().').');
            }
            $serverFilename = (string) $uploadResp->json('server_filename');

            $processResp = Http::withToken($token)
                ->timeout($timeout)
                ->acceptJson()
                ->post("https://{$server}/v1/process", [
                    'task' => $taskId,
                    'tool' => 'officepdf',
                    'files' => [
                        [
                            'server_filename' => $serverFilename,
                            'filename' => basename($docxFullPath),
                        ],
                    ],
                ]);

            if (! $processResp->successful()) {
                throw new RuntimeException('Error al procesar la conversión Office a PDF en iLovePDF (HTTP '.$processResp->status().').');
            }

            $downloadResp = Http::withToken($token)
                ->timeout($timeout)
                ->get("https://{$server}/v1/download/{$taskId}");

            if (! $downloadResp->successful()) {
                throw new RuntimeException('Error al descargar el PDF convertido desde iLovePDF (HTTP '.$downloadResp->status().').');
            }

            $pdfBinary = $downloadResp->body();
            if (! str_starts_with($pdfBinary, '%PDF-')) {
                throw new RuntimeException('El archivo descargado desde iLovePDF no corresponde a un documento PDF válido.');
            }

            Storage::disk('local')->put($outputStoragePath, $pdfBinary);

            return [
                'storage_path' => $outputStoragePath,
                'task_id' => $taskId,
                'duration_ms' => (int) round((microtime(true) - $startTime) * 1000),
            ];
        } catch (RuntimeException $e) {
            Log::warning('iLovePDF conversion failed', [
                'message' => $this->sanitizeMessage($e->getMessage()),
            ]);
            throw $e;
        } finally {
            $lock->release();
        }
    }

    protected function sanitizeMessage(string $message): string
    {
        $publicKey = (string) ($this->integrationConfig->resolveCredential('ilovepdf', 'public_key') ?? '');
        $secretKey = (string) ($this->integrationConfig->resolveCredential('ilovepdf', 'secret_key') ?? '');
        $sanitized = $message;
        if ($publicKey !== '') {
            $sanitized = str_replace($publicKey, '[REDACTED]', $sanitized);
        }
        if ($secretKey !== '') {
            $sanitized = str_replace($secretKey, '[REDACTED]', $sanitized);
        }

        return mb_substr($sanitized, 0, 300);
    }
}
