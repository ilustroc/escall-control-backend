<?php

namespace App\Services;

use App\Models\Advisor;
use App\Models\AdvisorAlias;
use App\Models\Client;
use App\Models\ContactResult;
use App\Models\ContactResultAlias;
use App\Models\Interaction;
use App\Models\PaymentPromise;
use App\Models\Portfolio;
use App\Models\PortfolioAlias;
use App\Models\StagingInteraction;
use App\Models\SyncCursor;
use App\Models\SyncRun;
use Carbon\Carbon;
use Exception;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class SpGestionesService
{
    /**
     * Nombre del procedimiento almacenado autorizado
     */
    public const SP_NAME = 'CALL ESCALL.sp_gestiones(?, ?)';

    /**
     * Ejecuta una ventana de sincronización.
     *
     * @param Carbon|null $startTime
     * @param Carbon|null $endTime
     * @param string $trigger 'scheduled', 'manual', 'retry'
     * @param bool $forceSimulation
     * @return SyncRun
     */
    public function syncWindow(
        ?Carbon $startTime = null,
        ?Carbon $endTime = null,
        string $trigger = 'scheduled',
        bool $forceSimulation = false,
        ?int $limit = null
    ): SyncRun {
        $now = Carbon::now('America/Lima');
        $cursor = SyncCursor::firstOrCreate(
            ['source_name' => 'sp_gestiones'],
            [
                'last_successful_cursor' => $now->copy()->subMinutes(15),
                'last_run_at' => null,
                'status' => 'idle',
                'consecutive_failures' => 0,
            ]
        );

        // Si no se especifican límites, usar ventana de 15 minutos con solapamiento de 5 minutos
        if (! $startTime || ! $endTime) {
            $baseTime = $cursor->last_successful_cursor ?? $now->copy()->subMinutes(15);
            $startTime = $baseTime->copy()->subMinutes(5); // 5 min de solapamiento
            $endTime = $now->copy();
        }

        $syncRun = SyncRun::create([
            'sync_cursor_id' => $cursor->id,
            'source_min_at' => $startTime,
            'source_max_at' => $endTime,
            'started_at' => $now,
            'status' => 'running',
            'trigger' => $trigger,
        ]);

        $cursor->update([
            'status' => 'running',
            'last_run_at' => $now,
        ]);

        try {
            $rawRows = [];

            if ($forceSimulation) {
                $rawRows = $this->generateSimulatedRows($startTime, $endTime);
            } else {
                try {
                    $rawRows = $this->fetchFromSource($startTime, $endTime);
                } catch (Throwable $e) {
                    Log::warning('Conexión con mysql_origen no disponible o fallo en SP: ' . $e->getMessage());
                    throw $e;
                }
            }

            if ($limit && count($rawRows) > $limit) {
                $rawRows = array_slice($rawRows, -$limit);
            }

            $stats = $this->processRows($rawRows, $syncRun);

            $syncRun->update([
                'finished_at' => Carbon::now('America/Lima'),
                'fetched_count' => $stats['fetched'],
                'valid_count' => $stats['valid'],
                'observed_count' => $stats['observed'],
                'inserted_count' => $stats['inserted'],
                'duplicate_count' => $stats['duplicate'],
                'status' => 'success',
            ]);

            $cursor->update([
                'last_successful_cursor' => $endTime,
                'next_run_at' => Carbon::now('America/Lima')->addMinutes(15),
                'status' => 'idle',
                'consecutive_failures' => 0,
            ]);

            return $syncRun;
        } catch (Throwable $e) {
            $syncRun->update([
                'finished_at' => Carbon::now('America/Lima'),
                'status' => 'failed',
                'error_summary' => $e->getMessage(),
            ]);

            $cursor->update([
                'status' => 'failed',
                'consecutive_failures' => $cursor->consecutive_failures + 1,
            ]);

            return $syncRun;
        }
    }

    /**
     * Consulta el procedimiento almacenado exclusivamente en la conexión read-only `mysql_origen`.
     */
    protected function fetchFromSource(Carbon $startTime, Carbon $endTime): array
    {
        $startStr = $startTime->format('Y-m-d H:i:s');
        $endStr = $endTime->format('Y-m-d H:i:s');

        // Ejecutar sobre mysql_origen
        return DB::connection('mysql_origen')->select(self::SP_NAME, [$startStr, $endStr]);
    }

    /**
     * Procesa y valida cada fila devuelta por el SP, almacenando en staging e insertando en escall_control.
     */
    public function processRows(array $rawRows, SyncRun $syncRun): array
    {
        $stats = [
            'fetched' => count($rawRows),
            'valid' => 0,
            'observed' => 0,
            'inserted' => 0,
            'duplicate' => 0,
        ];

        foreach ($rawRows as $row) {
            $rowObj = (object) $row;

            // Extraer y normalizar columnas observadas en el SP
            $managedAtRaw = $rowObj->{'fecha de gestión'} ?? $rowObj->managed_at ?? null;
            $docRaw = $rowObj->dni ?? $rowObj->document_number ?? null;
            $phoneRaw = $rowObj->{'teléfono'} ?? $rowObj->phone ?? null;
            $contactTypeRaw = $rowObj->{'tipo de contacto'} ?? $rowObj->contact_type ?? null;
            $resultTypeRaw = $rowObj->{'tipo de resultado'} ?? $rowObj->result_type ?? null;
            $observationRaw = $rowObj->{'observación'} ?? $rowObj->observation ?? null;
            $commitDateRaw = $rowObj->{'fecha pago'} ?? $rowObj->commitment_date ?? null;
            $commitAmountRaw = $rowObj->{'monto pago'} ?? $rowObj->commitment_amount ?? null;
            $advisorNameRaw = $rowObj->nombre ?? $rowObj->advisor_name ?? null;
            $portfolioCodeRaw = $rowObj->cartera ?? $rowObj->portfolio_code ?? null;

            // Limpieza de fechas inválidas como '0000-00-00'
            $parsedCommitDate = null;
            if ($commitDateRaw && ! in_array(trim((string)$commitDateRaw), ['0000-00-00', '0000-00-00 00:00:00', '', 'NULL', 'null'], true)) {
                try {
                    $c = Carbon::parse($commitDateRaw);
                    if ($c->year >= 2000 && $c->year <= 2100) {
                        $parsedCommitDate = $c->toDateString();
                    }
                } catch (Exception) {
                    $parsedCommitDate = null;
                }
            }

            $parsedCommitAmount = null;
            if ($commitAmountRaw !== null && is_numeric(str_replace(',', '', (string) $commitAmountRaw))) {
                $parsedCommitAmount = (float) str_replace(',', '', (string) $commitAmountRaw);
                if ($parsedCommitAmount <= 0) {
                    $parsedCommitAmount = null;
                }
            }

            // Normalización de documento conservando ceros a la izquierda
            $documentNumber = $docRaw !== null ? trim((string) $docRaw) : null;
            $phone = $phoneRaw !== null ? trim((string) $phoneRaw) : null;

            // Calcular huella digital SHA-256 para idempotencia
            $fingerprint = hash('sha256', implode('|', [
                'sp_gestiones',
                $managedAtRaw,
                $documentNumber,
                $phone,
                $resultTypeRaw,
                $parsedCommitAmount ?? '0.00',
                mb_strtoupper(trim((string) $advisorNameRaw)),
            ]));

            // Registrar en staging
            $staging = StagingInteraction::create([
                'sync_run_id' => $syncRun->id,
                'managed_at_raw' => (string) $managedAtRaw,
                'document_number_raw' => (string) $docRaw,
                'phone_raw' => (string) $phoneRaw,
                'contact_type_raw' => (string) $contactTypeRaw,
                'result_type_raw' => (string) $resultTypeRaw,
                'observation_raw' => (string) $observationRaw,
                'commitment_date_raw' => (string) $commitDateRaw,
                'commitment_amount_raw' => (string) $commitAmountRaw,
                'advisor_name_raw' => (string) $advisorNameRaw,
                'portfolio_code_raw' => (string) $portfolioCodeRaw,
                'raw_payload' => (array) $rowObj,
                'source_fingerprint' => $fingerprint,
                'status' => 'pending',
            ]);

            // Verificar si ya existe en interactions
            if (Interaction::where('source_fingerprint', $fingerprint)->exists()) {
                $staging->update(['status' => 'duplicate']);
                $stats['duplicate']++;
                continue;
            }

            // Resolver asesor mediante catálogo y alias
            $advisor = $this->resolveAdvisor($advisorNameRaw);
            $portfolio = $this->resolvePortfolio($portfolioCodeRaw);
            $contactResult = $this->resolveContactResult($resultTypeRaw);

            $validationErrors = [];
            if (! $advisor) {
                $validationErrors[] = "Asesor no homologado: '{$advisorNameRaw}'";
            }
            if (! $portfolio) {
                $validationErrors[] = "Cartera no homologada: '{$portfolioCodeRaw}'";
            }
            if (! $contactResult) {
                $validationErrors[] = "Tipificación no homologada: '{$resultTypeRaw}'";
            }
            if (! $documentNumber) {
                $validationErrors[] = 'Documento no proporcionado';
            }

            if (! empty($validationErrors)) {
                $staging->update([
                    'status' => 'observed',
                    'validation_errors' => $validationErrors,
                ]);
                $stats['observed']++;
                continue;
            }

            // Resolver cliente si ya existe registrado por asignación previa (sin inventar titulares falsos)
            $client = Client::where('document_number', $documentNumber)->first();

            $managedAt = null;
            try {
                $managedAt = Carbon::parse($managedAtRaw, 'America/Lima');
            } catch (Exception) {
                $managedAt = Carbon::now('America/Lima');
            }

            $interaction = Interaction::create([
                'sync_run_id' => $syncRun->id,
                'source_fingerprint' => $fingerprint,
                'managed_at' => $managedAt,
                'client_id' => $client?->id,
                'advisor_id' => $advisor->id,
                'portfolio_id' => $portfolio->id,
                'contact_result_id' => $contactResult->id,
                'document_number' => $documentNumber,
                'phone' => $phone,
                'channel' => 'call',
                'duration_seconds' => 0,
                'observation' => $observationRaw,
                'contact_type_raw' => $contactTypeRaw,
                'result_type_raw' => $resultTypeRaw,
                'commitment_date_raw' => $parsedCommitDate,
                'commitment_amount_raw' => $parsedCommitAmount,
                'advisor_name_raw' => $advisorNameRaw,
                'portfolio_code_raw' => $portfolioCodeRaw,
                'source_system' => 'ESCALL.sp_gestiones',
                'is_valid' => true,
            ]);

            // Derivar promesa de pago si y solo si la tipificación es PROMESA DE PAGO (ID 4)
            // con fecha válida y monto positivo (según especificación sección 7)
            if ($contactResult->id === ContactResult::PROMESA_DE_PAGO && $parsedCommitDate && $parsedCommitAmount > 0) {
                PaymentPromise::updateOrCreate(
                    ['interaction_id' => $interaction->id],
                    [
                        'client_id' => $client?->id,
                        'advisor_id' => $advisor->id,
                        'portfolio_id' => $portfolio->id,
                        'promise_date' => $parsedCommitDate,
                        'amount' => $parsedCommitAmount,
                        'status' => $parsedCommitDate === Carbon::today('America/Lima')->toDateString()
                            ? PaymentPromise::STATUS_VENCE_HOY
                            : ($parsedCommitDate < Carbon::today('America/Lima')->toDateString()
                                ? PaymentPromise::STATUS_VENCIDA
                                : PaymentPromise::STATUS_PENDIENTE),
                        'notes' => 'Derivada automáticamente de interacción ' . $interaction->id,
                    ]
                );
            }

            $staging->update(['status' => 'processed']);
            $stats['valid']++;
            $stats['inserted']++;
        }

        return $stats;
    }

    /**
     * Reprocesa todos los registros observados en staging tras actualizar las reglas de homologación.
     */
    public function reprocessObserved(): array
    {
        $observed = StagingInteraction::where('status', 'observed')->get();
        $stats = [
            'total' => $observed->count(),
            'processed' => 0,
            'duplicate' => 0,
            'still_observed' => 0,
        ];

        foreach ($observed as $staging) {
            $fingerprint = $staging->source_fingerprint;

            if (Interaction::where('source_fingerprint', $fingerprint)->exists()) {
                $staging->update(['status' => 'duplicate']);
                $stats['duplicate']++;
                continue;
            }

            $advisor = $this->resolveAdvisor($staging->advisor_name_raw);
            $portfolio = $this->resolvePortfolio($staging->portfolio_code_raw);
            $contactResult = $this->resolveContactResult($staging->result_type_raw);
            $documentNumber = $staging->document_number_raw ? trim((string) $staging->document_number_raw) : null;

            $validationErrors = [];
            if (! $advisor) {
                $validationErrors[] = "Asesor no homologado: '{$staging->advisor_name_raw}'";
            }
            if (! $portfolio) {
                $validationErrors[] = "Cartera no homologada: '{$staging->portfolio_code_raw}'";
            }
            if (! $contactResult) {
                $validationErrors[] = "Tipificación no homologada: '{$staging->result_type_raw}'";
            }
            if (! $documentNumber) {
                $validationErrors[] = 'Documento no proporcionado';
            }

            if (! empty($validationErrors)) {
                $staging->update([
                    'status' => 'observed',
                    'validation_errors' => $validationErrors,
                ]);
                $stats['still_observed']++;
                continue;
            }

            $client = Client::where('document_number', $documentNumber)->first();

            $managedAt = null;
            try {
                $managedAt = Carbon::parse($staging->managed_at_raw, 'America/Lima');
            } catch (Exception) {
                $managedAt = Carbon::now('America/Lima');
            }

            $rawDate = $staging->commitment_date_raw;
            $parsedCommitDate = null;
            if ($rawDate && ! in_array(trim((string)$rawDate), ['0000-00-00', '0000-00-00 00:00:00', '', 'NULL', 'null'], true)) {
                try {
                    $c = Carbon::parse($rawDate);
                    if ($c->year >= 2000 && $c->year <= 2100) {
                        $parsedCommitDate = $c->toDateString();
                    }
                } catch (Exception) {
                    $parsedCommitDate = null;
                }
            }
            $parsedCommitAmount = $staging->commitment_amount_raw ? (float) $staging->commitment_amount_raw : null;

            $interaction = Interaction::create([
                'sync_run_id' => $staging->sync_run_id,
                'source_fingerprint' => $fingerprint,
                'managed_at' => $managedAt,
                'client_id' => $client?->id,
                'advisor_id' => $advisor->id,
                'portfolio_id' => $portfolio->id,
                'contact_result_id' => $contactResult->id,
                'document_number' => $documentNumber,
                'phone' => $staging->phone_raw,
                'channel' => 'call',
                'duration_seconds' => 0,
                'observation' => $staging->observation_raw,
                'contact_type_raw' => $staging->contact_type_raw,
                'result_type_raw' => $staging->result_type_raw,
                'commitment_date_raw' => $parsedCommitDate,
                'commitment_amount_raw' => $parsedCommitAmount,
                'advisor_name_raw' => $staging->advisor_name_raw,
                'portfolio_code_raw' => $staging->portfolio_code_raw,
                'source_system' => 'ESCALL.sp_gestiones',
                'is_valid' => true,
            ]);

            if ($contactResult->id === ContactResult::PROMESA_DE_PAGO && $parsedCommitDate && $parsedCommitAmount > 0) {
                PaymentPromise::updateOrCreate(
                    ['interaction_id' => $interaction->id],
                    [
                        'client_id' => $client?->id,
                        'advisor_id' => $advisor->id,
                        'portfolio_id' => $portfolio->id,
                        'promise_date' => $parsedCommitDate,
                        'amount' => $parsedCommitAmount,
                        'status' => $parsedCommitDate === Carbon::today('America/Lima')->toDateString()
                            ? PaymentPromise::STATUS_VENCE_HOY
                            : ($parsedCommitDate < Carbon::today('America/Lima')->toDateString()
                                ? PaymentPromise::STATUS_VENCIDA
                                : PaymentPromise::STATUS_PENDIENTE),
                        'notes' => 'Derivada automáticamente de interacción ' . $interaction->id,
                    ]
                );
            }

            $staging->update([
                'status' => 'processed',
                'validation_errors' => null,
            ]);
            $stats['processed']++;
        }

        return $stats;
    }

    /**
     * Resuelve el asesor mediante alias o coincidencia exacta de nombre.
     */
    protected function resolveAdvisor(?string $advisorName): ?Advisor
    {
        if (! $advisorName) {
            return null;
        }

        $clean = mb_strtoupper(trim($advisorName));

        // 1. Buscar en tabla de alias
        $alias = AdvisorAlias::where('alias_raw', $clean)->first();
        if ($alias) {
            return $alias->advisor;
        }

        // 2. Buscar por coincidencia normalizada
        $advisor = Advisor::where('normalized_name', $clean)
            ->orWhere('name', $clean)
            ->first();

        if ($advisor) {
            // Guardar alias para futuras consultas
            AdvisorAlias::firstOrCreate(
                ['advisor_id' => $advisor->id, 'alias_raw' => $clean]
            );
            return $advisor;
        }

        // 3. Auto-crear asesor si proviene del SP oficial
        $advisorCode = 'ADV_' . strtoupper(substr(md5($clean), 0, 8));
        $advisorEmail = strtolower(\Illuminate\Support\Str::slug($clean, '.')) . '@escall.pe';
        $advisor = Advisor::create([
            'code' => $advisorCode,
            'name' => ucwords(mb_strtolower($clean)),
            'normalized_name' => $clean,
            'email' => $advisorEmail,
            'active' => true,
        ]);

        AdvisorAlias::create([
            'advisor_id' => $advisor->id,
            'alias_raw' => $clean,
        ]);

        return $advisor;
    }

    /**
     * Resuelve la cartera mediante alias o código/nombre.
     */
    protected function resolvePortfolio(?string $portfolioCode): ?Portfolio
    {
        if (! $portfolioCode) {
            return null;
        }

        $clean = mb_strtoupper(trim($portfolioCode));

        $alias = PortfolioAlias::where('alias_raw', $clean)->first();
        if ($alias) {
            return $alias->portfolio;
        }

        $portfolio = Portfolio::where('code', $clean)
            ->orWhere('name', $clean)
            ->first();

        if ($portfolio) {
            PortfolioAlias::firstOrCreate(
                ['portfolio_id' => $portfolio->id, 'alias_raw' => $clean]
            );
            return $portfolio;
        }

        // Auto-crear cartera si proviene del SP oficial
        $portfolio = Portfolio::create([
            'code' => $clean,
            'name' => $clean,
            'entity_id' => 1,
            'active' => true,
        ]);

        PortfolioAlias::create([
            'portfolio_id' => $portfolio->id,
            'alias_raw' => $clean,
        ]);

        return $portfolio;
    }

    /**
     * Resuelve el resultado de contacto mediante alias o nombre oficial.
     */
    protected function resolveContactResult(?string $resultType): ?ContactResult
    {
        if (! $resultType) {
            return null;
        }

        $clean = mb_strtoupper(trim($resultType));

        $alias = ContactResultAlias::where('alias_raw', $clean)->first();
        if ($alias) {
            return $alias->result;
        }

        $result = ContactResult::where('name', $clean)
            ->orWhere('code', $clean)
            ->first();

        if (! $result) {
            foreach (ContactResult::all() as $cr) {
                if (str_contains($clean, $cr->name) || str_contains($cr->name, $clean)) {
                    $result = $cr;
                    break;
                }
            }
        }

        if ($result) {
            ContactResultAlias::firstOrCreate(
                ['contact_result_id' => $result->id, 'alias_raw' => $clean]
            );
            return $result;
        }

        return null;
    }

    /**
     * Generador de datos simulados para entornos de prueba sin acceso directo a producción.
     */
    public function generateSimulatedRows(Carbon $startTime, Carbon $endTime): array
    {
        return [
            [
                'fecha de gestión' => $endTime->copy()->subMinutes(8)->format('Y-m-d H:i:s'),
                'dni' => '45892104',
                'teléfono' => '987654321',
                'tipo de contacto' => 'CONTACTO DIRECTO',
                'tipo de resultado' => 'PROMESA DE PAGO',
                'observación' => 'Compromiso para cancelar el saldo en agencia.',
                'fecha pago' => Carbon::today('America/Lima')->addDays(2)->toDateString(),
                'monto pago' => '750.00',
                'nombre' => 'JUAN PEREZ',
                'cartera' => 'CARTERA A',
            ],
            [
                'fecha de gestión' => $endTime->copy()->subMinutes(4)->format('Y-m-d H:i:s'),
                'dni' => '71239845',
                'teléfono' => '976543210',
                'tipo de contacto' => 'INDIRECTO',
                'tipo de resultado' => 'ENCARGO EN DOMICILIO(PAPA, MAMA, HERMANOS, CONYUGUE)',
                'observación' => 'Se deja recado con familiar para contactarse urgentemente.',
                'fecha pago' => '0000-00-00',
                'monto pago' => '0.00',
                'nombre' => 'JUAN PEREZ',
                'cartera' => 'CARTERA A',
            ],
        ];
    }
}
