<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Adaptador REST endurecido para iLovePDF API v1 (https://developer.ilovepdf.com/).
 * - Configuración centralizada en config/services.php (nunca en frontend).
 * - Valida dominio del servidor devuelto por iLovePDF (mitigación SSRF).
 * - Valida cabecera binaria %PDF- del resultado descargado.
 * - Evita conversiones duplicadas concurrentes mediante Cache::lock.
 * - Sanitiza mensajes de error sin exponer claves ni tokens.
 */
class ILovePdfService
{
    public function isConfigured(): bool
    {
        return trim((string) config('services.ilovepdf.public_key', '')) !== ''
            && trim((string) config('services.ilovepdf.secret_key', '')) !== '';
    }

    /**
     * Valida que el servidor asignado por iLovePDF pertenezca estrictamente a *.ilovepdf.com.
     */
    public function isValidILovePdfServer(string $server): bool
    {
        $clean = strtolower(trim($server));

        return (bool) preg_match('/^[a-z0-9-]+(\.[a-z0-9-]+)*\.ilovepdf\.com$/', $clean);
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
            throw new RuntimeException(
                'iLovePDF API sin configurar. Defina ILOVEPDF_PUBLIC_KEY e ILOVEPDF_SECRET_KEY en el servidor backend.'
            );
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
            throw new RuntimeException('Ya existe una conversión en curso para este documento. Espere unos segundos.');
        }

        $timeout = (int) config('services.ilovepdf.timeout', 45);
        $startTime = microtime(true);

        try {
            // 1. Autenticación (POST /v1/auth con public_key oficial)
            $authUrl = (string) config('services.ilovepdf.auth_url', 'https://api.ilovepdf.com/v1/auth');
            $authResp = Http::timeout(min(20, $timeout))->acceptJson()->post($authUrl, [
                'public_key' => (string) config('services.ilovepdf.public_key'),
            ]);

            if ($authResp->status() === 429) {
                throw new RuntimeException('Límite de peticiones de iLovePDF alcanzado (HTTP 429). Intente nuevamente más tarde.');
            }
            if (! $authResp->successful() || ! is_string($authResp->json('token'))) {
                throw new RuntimeException('Autenticación rechazada por iLovePDF API (HTTP '.$authResp->status().').');
            }
            $token = (string) $authResp->json('token');

            // 2. Iniciar tarea officepdf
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

            // 3. Cargar archivo DOCX
            $uploadResp = Http::withToken($token)
                ->timeout($timeout)
                ->acceptJson()
                ->attach('file', (string) file_get_contents($docxFullPath), basename($docxFullPath))
                ->post("https://{$server}/v1/upload", [
                    'task' => $taskId,
                ]);

            if (! $uploadResp->successful() || ! is_string($uploadResp->json('server_filename'))) {
                throw new RuntimeException('Error al cargar el archivo DOCX a iLovePDF (HTTP '.$uploadResp->status().').');
            }
            $serverFilename = (string) $uploadResp->json('server_filename');

            // 4. Procesar conversión Office -> PDF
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

            // 5. Descargar PDF resultado y verificar cabecera binaria %PDF-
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
        $publicKey = (string) config('services.ilovepdf.public_key', '');
        $secretKey = (string) config('services.ilovepdf.secret_key', '');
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
