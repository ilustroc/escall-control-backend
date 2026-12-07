<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Adaptador REST para iLovePDF API v1 (https://developer.ilovepdf.com/).
 * Las credenciales privadas residen exclusivamente en el backend (.env).
 */
class ILovePdfService
{
    protected string $authUrl = 'https://api.ilovepdf.com/v1/auth';

    public function isConfigured(): bool
    {
        return trim((string) env('ILOVEPDF_PUBLIC_KEY', '')) !== ''
            && trim((string) env('ILOVEPDF_SECRET_KEY', '')) !== '';
    }

    /**
     * Convierte un archivo DOCX privado a PDF mediante el flujo oficial de iLovePDF:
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

        if (! file_exists($docxFullPath)) {
            throw new RuntimeException('El documento DOCX de origen no existe en almacenamiento privado.');
        }

        $startTime = microtime(true);

        // 1. Autenticación
        $authResp = Http::timeout(20)->post($this->authUrl, [
            'public_key' => env('ILOVEPDF_PUBLIC_KEY'),
        ]);
        if (! $authResp->successful() || ! $authResp->json('token')) {
            throw new RuntimeException('No se pudo autenticar con iLovePDF API (HTTP '.$authResp->status().').');
        }
        $token = (string) $authResp->json('token');

        // 2. Iniciar tarea officepdf
        $startResp = Http::withToken($token)->timeout(20)->get('https://api.ilovepdf.com/v1/start/officepdf');
        if (! $startResp->successful()) {
            throw new RuntimeException('No se pudo iniciar la tarea officepdf en iLovePDF.');
        }
        $server = (string) $startResp->json('server');
        $taskId = (string) $startResp->json('task');

        // 3. Cargar archivo DOCX
        $uploadResp = Http::withToken($token)
            ->timeout(40)
            ->attach('file', file_get_contents($docxFullPath), basename($docxFullPath))
            ->post("https://{$server}/v1/upload", [
                'task' => $taskId,
            ]);
        if (! $uploadResp->successful() || ! $uploadResp->json('server_filename')) {
            throw new RuntimeException('Error al cargar el archivo DOCX a iLovePDF.');
        }
        $serverFilename = (string) $uploadResp->json('server_filename');

        // 4. Procesar conversión
        $processResp = Http::withToken($token)->timeout(60)->post("https://{$server}/v1/process", [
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
            throw new RuntimeException('Error al procesar la conversión Office a PDF en iLovePDF.');
        }

        // 5. Descargar PDF resultado
        $downloadResp = Http::withToken($token)->timeout(60)->get("https://{$server}/v1/download/{$taskId}");
        if (! $downloadResp->successful()) {
            throw new RuntimeException('Error al descargar el PDF convertido desde iLovePDF.');
        }

        Storage::disk('local')->put($outputStoragePath, $downloadResp->body());

        return [
            'storage_path' => $outputStoragePath,
            'task_id' => $taskId,
            'duration_ms' => (int) round((microtime(true) - $startTime) * 1000),
        ];
    }
}
