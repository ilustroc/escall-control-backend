<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Servicio de correo transaccional para Brevo API v3 (https://developers.brevo.com/).
 * Resuelve la API Key cifrada mediante IntegrationConfigService.
 */
class BrevoMailService
{
    public function __construct(
        protected IntegrationConfigService $integrationConfig
    ) {}

    public function isConfigured(): bool
    {
        return $this->integrationConfig->hasAllRequiredCredentials('brevo');
    }

    /**
     * Comprueba conectividad y validez de la API Key contra GET /v3/account sin enviar correos.
     *
     * @return array{ok: bool, status_code: string, message: string, duration_ms: int}
     */
    public function testConnection(): array
    {
        if (! $this->isConfigured()) {
            return [
                'ok' => false,
                'status_code' => 'UNCONFIGURED',
                'message' => 'Brevo API no cuenta con API Key configurada.',
                'duration_ms' => 0,
            ];
        }

        if (! $this->integrationConfig->isProviderEnabled('brevo')) {
            return [
                'ok' => false,
                'status_code' => 'DISABLED',
                'message' => 'La integración Brevo API se encuentra desactivada.',
                'duration_ms' => 0,
            ];
        }

        $apiKey = (string) $this->integrationConfig->resolveCredential('brevo', 'api_key');
        $baseUrl = rtrim((string) config('services.brevo.api_url', 'https://api.brevo.com/v3'), '/');
        $timeout = (int) config('services.brevo.timeout', 20);
        $t0 = microtime(true);

        try {
            $resp = Http::timeout($timeout)
                ->withHeaders(['api-key' => $apiKey])
                ->acceptJson()
                ->get("{$baseUrl}/account");
            $ms = (int) round((microtime(true) - $t0) * 1000);

            if ($resp->status() === 401 || $resp->status() === 403) {
                return [
                    'ok' => false,
                    'status_code' => 'INVALID_CREDENTIALS',
                    'message' => 'API Key rechazada por Brevo.',
                    'duration_ms' => $ms,
                ];
            }

            if ($resp->status() === 429) {
                return [
                    'ok' => false,
                    'status_code' => 'RATE_LIMITED',
                    'message' => 'Límite de solicitudes de Brevo alcanzado (HTTP 429).',
                    'duration_ms' => $ms,
                ];
            }

            if (! $resp->successful()) {
                return [
                    'ok' => false,
                    'status_code' => 'HTTP_'.$resp->status(),
                    'message' => 'Error de respuesta de Brevo API (HTTP '.$resp->status().').',
                    'duration_ms' => $ms,
                ];
            }

            return [
                'ok' => true,
                'status_code' => 'CONNECTED',
                'message' => 'Conexión verificada correctamente con Brevo API.',
                'duration_ms' => $ms,
            ];
        } catch (\Throwable) {
            return [
                'ok' => false,
                'status_code' => 'CONNECTION_ERROR',
                'message' => 'No se pudo conectar con Brevo API.',
                'duration_ms' => (int) round((microtime(true) - $t0) * 1000),
            ];
        }
    }

    /**
     * Envía un correo de comprobación sin datos personales ni de clientes reales.
     *
     * @return array{ok: bool, status_code: string, message: string, message_id: ?string}
     */
    public function sendTestEmail(string $recipientEmail): array
    {
        if (! $this->isConfigured() || ! $this->integrationConfig->isProviderEnabled('brevo')) {
            return [
                'ok' => false,
                'status_code' => 'UNAVAILABLE',
                'message' => 'Configure y habilite Brevo API antes de enviar un correo de comprobación.',
                'message_id' => null,
            ];
        }

        $config = $this->integrationConfig->getConfig('brevo');
        $settings = is_array($config->settings) ? $config->settings : [];
        $senderName = trim((string) ($settings['sender_name'] ?? config('services.brevo.sender_name', 'ESCALL Control')));
        $senderEmail = trim((string) ($settings['sender_email'] ?? config('services.brevo.sender_email', '')));

        if ($senderEmail === '') {
            return [
                'ok' => false,
                'status_code' => 'MISSING_SENDER',
                'message' => 'Configure un correo remitente autorizado por Brevo antes de enviar pruebas.',
                'message_id' => null,
            ];
        }

        $apiKey = (string) $this->integrationConfig->resolveCredential('brevo', 'api_key');
        $baseUrl = rtrim((string) config('services.brevo.api_url', 'https://api.brevo.com/v3'), '/');
        $timeout = (int) config('services.brevo.timeout', 20);

        try {
            $resp = Http::timeout($timeout)
                ->withHeaders(['api-key' => $apiKey])
                ->acceptJson()
                ->post("{$baseUrl}/smtp/email", [
                    'sender' => [
                        'name' => $senderName ?: 'ESCALL Control',
                        'email' => $senderEmail,
                    ],
                    'to' => [
                        ['email' => $recipientEmail],
                    ],
                    'subject' => 'ESCALL Control — Comprobación de correo transaccional',
                    'htmlContent' => '<p>Este es un mensaje técnico de comprobación enviado desde el panel administrativo de ESCALL Control. No contiene datos personales ni registros de clientes.</p>',
                ]);

            if (! $resp->successful()) {
                Log::warning('Brevo test email failed', ['status' => $resp->status()]);

                return [
                    'ok' => false,
                    'status_code' => 'HTTP_'.$resp->status(),
                    'message' => 'Brevo rechazó el envío de comprobación (HTTP '.$resp->status().').',
                    'message_id' => null,
                ];
            }

            return [
                'ok' => true,
                'status_code' => 'SENT',
                'message' => 'Correo de comprobación enviado correctamente.',
                'message_id' => $resp->json('messageId') ? (string) $resp->json('messageId') : null,
            ];
        } catch (\Throwable) {
            return [
                'ok' => false,
                'status_code' => 'CONNECTION_ERROR',
                'message' => 'Error de red al enviar correo de comprobación vía Brevo.',
                'message_id' => null,
            ];
        }
    }
}
