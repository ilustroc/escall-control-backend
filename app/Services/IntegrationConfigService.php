<?php

namespace App\Services;

use App\Models\IntegrationAuditLog;
use App\Models\IntegrationConfig;
use App\Models\IntegrationCredential;
use App\Models\User;
use Carbon\Carbon;
use RuntimeException;

/**
 * Servicio centralizado de configuración y resolución híbrida de credenciales.
 *
 * Orden de resolución:
 * 1. Configuración exclusiva/bloqueada en servidor (locked_by_server = true).
 * 2. Credenciales cifradas almacenadas en MySQL (integration_credentials).
 * 3. Configuración de respaldo en .env (config/services.php), cuando exista.
 *
 * Nunca devuelve secretos en texto plano al frontend ni los guarda en logs o cachés.
 */
class IntegrationConfigService
{
    public const PROVIDERS_META = [
        'ilovepdf' => [
            'display_name' => 'iLovePDF API',
            'category' => 'external',
            'required_credentials' => ['public_key', 'secret_key'],
            'allowed_settings' => [],
        ],
        'brevo' => [
            'display_name' => 'Brevo API',
            'category' => 'external',
            'required_credentials' => ['api_key'],
            'allowed_settings' => ['sender_name', 'sender_email'],
        ],
        'alerts' => [
            'display_name' => 'Alertas API',
            'category' => 'internal',
            'required_credentials' => [],
            'allowed_settings' => ['enabled_categories', 'enabled_priorities', 'channels'],
        ],
    ];

    public function ensureDefaultsExist(): void
    {
        foreach (self::PROVIDERS_META as $provider => $meta) {
            IntegrationConfig::firstOrCreate(
                ['provider' => $provider],
                [
                    'display_name' => $meta['display_name'],
                    'category' => $meta['category'],
                    'enabled' => $provider === 'alerts',
                    'configuration_source' => $this->isLockedByServer($provider) ? 'server' : 'system',
                    'status' => $provider === 'alerts' ? 'connected' : 'unconfigured',
                    'settings' => $this->defaultSettingsFor($provider),
                ]
            );
        }
    }

    public function getConfig(string $provider): IntegrationConfig
    {
        if (! isset(self::PROVIDERS_META[$provider])) {
            throw new RuntimeException("Proveedor de integración no autorizado: {$provider}.");
        }

        $this->ensureDefaultsExist();

        return IntegrationConfig::with(['credentials', 'updatedByUser'])
            ->where('provider', $provider)
            ->firstOrFail();
    }

    public function isLockedByServer(string $provider): bool
    {
        return (bool) config("services.{$provider}.locked_by_server", false);
    }

    /**
     * Resuelve el valor descifrado de una credencial exclusivamente para uso interno del backend.
     */
    public function resolveCredential(string $provider, string $credentialName): ?string
    {
        $envFallback = trim((string) config("services.{$provider}.{$credentialName}", ''));

        if ($this->isLockedByServer($provider)) {
            return $envFallback !== '' ? $envFallback : null;
        }

        $config = IntegrationConfig::where('provider', $provider)->first();
        if ($config) {
            $cred = IntegrationCredential::where('integration_id', $config->id)
                ->where('credential_name', $credentialName)
                ->first();
            if ($cred && is_string($cred->encrypted_value) && trim($cred->encrypted_value) !== '') {
                return trim($cred->encrypted_value);
            }
        }

        return $envFallback !== '' ? $envFallback : null;
    }

    public function isProviderEnabled(string $provider): bool
    {
        if ($this->isLockedByServer($provider)) {
            return true;
        }
        $config = IntegrationConfig::where('provider', $provider)->first();

        return $config ? (bool) $config->enabled : false;
    }

    public function hasAllRequiredCredentials(string $provider): bool
    {
        $required = self::PROVIDERS_META[$provider]['required_credentials'] ?? [];
        foreach ($required as $key) {
            if ($this->resolveCredential($provider, $key) === null) {
                return false;
            }
        }

        return true;
    }

    public function resolveConfigurationSource(IntegrationConfig $config): string
    {
        if ($this->isLockedByServer($config->provider)) {
            return 'server';
        }
        if ($config->credentials->isNotEmpty()) {
            return 'system';
        }
        $required = self::PROVIDERS_META[$config->provider]['required_credentials'] ?? [];
        foreach ($required as $key) {
            if (trim((string) config("services.{$config->provider}.{$key}", '')) !== '') {
                return 'server';
            }
        }

        return 'system';
    }

    /**
     * Actualiza credenciales cifradas y settings no sensibles.
     * Los campos vacíos conservan la credencial existente.
     */
    public function updateProvider(
        string $provider,
        array $credentialsInput,
        array $settingsInput,
        ?bool $enabled,
        User $actor
    ): IntegrationConfig {
        $config = $this->getConfig($provider);

        if ($this->isLockedByServer($provider)) {
            throw new RuntimeException('Esta integración está bloqueada y administrada desde el servidor.');
        }

        $meta = self::PROVIDERS_META[$provider];
        $updatedFields = [];

        // Guardar únicamente credenciales no vacías (campos vacíos conservan el valor previo)
        foreach ($meta['required_credentials'] as $credKey) {
            if (array_key_exists($credKey, $credentialsInput)) {
                $rawVal = trim((string) ($credentialsInput[$credKey] ?? ''));
                if ($rawVal !== '') {
                    IntegrationCredential::updateOrCreate(
                        [
                            'integration_id' => $config->id,
                            'credential_name' => $credKey,
                        ],
                        [
                            'encrypted_value' => $rawVal,
                            'updated_by' => $actor->id,
                        ]
                    );
                    $updatedFields[] = $credKey;
                }
            }
        }

        // Guardar únicamente settings no sensibles permitidos
        $currentSettings = is_array($config->settings) ? $config->settings : $this->defaultSettingsFor($provider);
        foreach ($meta['allowed_settings'] as $settingKey) {
            if (array_key_exists($settingKey, $settingsInput)) {
                $currentSettings[$settingKey] = $settingsInput[$settingKey];
                $updatedFields[] = $settingKey;
            }
        }

        $nextEnabled = $enabled !== null ? $enabled : (bool) $config->enabled;
        $config->load('credentials');
        $hasCreds = $this->hasAllRequiredCredentials($provider);

        // No marcar "connected" únicamente por guardar credenciales: queda "configured" (pendiente de comprobación) o "disabled"
        $nextStatus = ! $hasCreds
            ? 'unconfigured'
            : (! $nextEnabled ? 'disabled' : ($config->status === 'connected' && empty($updatedFields) ? 'connected' : 'configured'));

        $config->update([
            'enabled' => $nextEnabled,
            'configuration_source' => $this->resolveConfigurationSource($config),
            'status' => $nextStatus,
            'settings' => $currentSettings,
            'updated_by' => $actor->id,
            'created_by' => $config->created_by ?? $actor->id,
        ]);

        $this->recordAudit($config, $actor, 'update_config', 'success', [
            'updated_fields' => $updatedFields,
            'enabled' => $nextEnabled,
        ]);

        return $config->fresh(['credentials', 'updatedByUser']);
    }

    public function setEnabled(string $provider, bool $enabled, User $actor): IntegrationConfig
    {
        $config = $this->getConfig($provider);
        if ($this->isLockedByServer($provider)) {
            throw new RuntimeException('Esta integración está administrada desde el servidor.');
        }

        $hasCreds = $this->hasAllRequiredCredentials($provider);
        $nextStatus = ! $hasCreds
            ? 'unconfigured'
            : ($enabled ? ($config->last_success_at ? 'connected' : 'configured') : 'disabled');

        $config->update([
            'enabled' => $enabled,
            'status' => $nextStatus,
            'updated_by' => $actor->id,
        ]);

        $this->recordAudit($config, $actor, $enabled ? 'enable' : 'disable', 'success', [
            'enabled' => $enabled,
        ]);

        return $config->fresh(['credentials', 'updatedByUser']);
    }

    public function deleteCredentials(string $provider, User $actor): IntegrationConfig
    {
        $config = $this->getConfig($provider);
        if ($this->isLockedByServer($provider)) {
            throw new RuntimeException('No se pueden eliminar credenciales administradas desde el servidor.');
        }

        $deletedNames = $config->credentials()->pluck('credential_name')->all();
        $config->credentials()->delete();

        $config->update([
            'enabled' => false,
            'status' => 'unconfigured',
            'last_error_code' => null,
            'updated_by' => $actor->id,
        ]);

        $this->recordAudit($config, $actor, 'delete_credentials', 'success', [
            'deleted_fields' => $deletedNames,
        ]);

        return $config->fresh(['credentials', 'updatedByUser']);
    }

    public function recordCheckResult(
        IntegrationConfig $config,
        bool $ok,
        ?string $errorCode,
        User $actor,
        string $action = 'test_connection',
        array $extraMeta = []
    ): IntegrationConfig {
        $now = Carbon::now('America/Lima');
        $config->update([
            'status' => $ok ? 'connected' : ($config->enabled ? 'error' : 'disabled'),
            'last_checked_at' => $now,
            'last_success_at' => $ok ? $now : $config->last_success_at,
            'last_error_code' => $ok ? null : ($errorCode ? mb_substr($errorCode, 0, 110) : 'CONNECTION_ERROR'),
        ]);

        $this->recordAudit($config, $actor, $action, $ok ? 'success' : 'error', array_merge([
            'error_code' => $ok ? null : $errorCode,
        ], $extraMeta));

        return $config->fresh(['credentials', 'updatedByUser']);
    }

    public function recordAudit(
        IntegrationConfig $config,
        ?User $actor,
        string $action,
        string $result,
        array $metadata = []
    ): void {
        // Sanitización defensiva: eliminar cualquier clave sospechosa
        $safeMeta = [];
        foreach ($metadata as $k => $v) {
            if (preg_match('/(key|secret|token|password|credential_value)/i', (string) $k)) {
                continue;
            }
            $safeMeta[$k] = $v;
        }

        IntegrationAuditLog::create([
            'integration_id' => $config->id,
            'user_id' => $actor?->id,
            'action' => $action,
            'result' => $result,
            'metadata' => $safeMeta,
            'created_at' => Carbon::now('America/Lima'),
        ]);
    }

    public function formatSummary(IntegrationConfig $config): array
    {
        $source = $this->resolveConfigurationSource($config);
        $locked = $this->isLockedByServer($config->provider);
        $required = self::PROVIDERS_META[$config->provider]['required_credentials'] ?? [];

        $configuredFields = [];
        foreach ($required as $key) {
            if ($this->resolveCredential($config->provider, $key) !== null) {
                $configuredFields[] = $key;
            }
        }

        $isConfigured = count($configuredFields) === count($required);

        return [
            'provider' => $config->provider,
            'displayName' => $config->display_name,
            'category' => $config->category,
            'enabled' => (bool) $config->enabled,
            'isConfigured' => $isConfigured,
            'lockedByServer' => $locked,
            'configurationSource' => $source,
            'configurationSourceLabel' => $source === 'server'
                ? 'Administrada desde el servidor'
                : 'Administrada desde el sistema',
            'status' => $this->mapStatusLabel($config->status, $isConfigured, (bool) $config->enabled),
            'statusCode' => $config->status,
            'configuredFields' => $configuredFields,
            'settings' => $config->settings ?? $this->defaultSettingsFor($config->provider),
            'lastCheckedAt' => $config->last_checked_at?->timezone('America/Lima')->format('d/m/Y H:i'),
            'lastSuccessAt' => $config->last_success_at?->timezone('America/Lima')->format('d/m/Y H:i'),
            'lastErrorCode' => $config->last_error_code,
            'updatedAt' => $config->updated_at?->timezone('America/Lima')->format('d/m/Y H:i'),
            'updatedBy' => $config->updatedByUser?->name,
        ];
    }

    protected function mapStatusLabel(string $code, bool $isConfigured, bool $enabled): string
    {
        if (! $isConfigured) {
            return 'Sin configurar';
        }
        if (! $enabled) {
            return 'Desactivado';
        }

        return match ($code) {
            'connected' => 'Conectado',
            'error' => 'Error',
            'configured' => 'Disponible',
            default => 'Sin configurar',
        };
    }

    protected function defaultSettingsFor(string $provider): array
    {
        return match ($provider) {
            'brevo' => [
                'sender_name' => (string) config('services.brevo.sender_name', 'ESCALL Control'),
                'sender_email' => (string) config('services.brevo.sender_email', ''),
            ],
            'alerts' => [
                'enabled_categories' => ['promesas', 'sincronizacion', 'importaciones', 'pagos', 'documentos'],
                'enabled_priorities' => ['Crítica', 'Alta', 'Media', 'Informativa'],
                'channels' => ['interno', 'navegador'],
            ],
            default => [],
        };
    }
}
