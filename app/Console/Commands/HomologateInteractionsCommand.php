<?php

namespace App\Console\Commands;

use App\Services\DatabaseGuard;
use App\Support\OfficialTypificationCatalog;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class HomologateInteractionsCommand extends Command
{
    protected $signature = 'escall:homologate-interactions
                            {--batch=1000 : Tamaño de lote por transacción}
                            {--dry-run : Simular sin modificar registros en escarperu_control}';

    protected $description = 'Sincroniza la paleta oficial de 17 tipificaciones, homologa gestiones existentes por result_type_raw y respalda promesas de pago válidas sin generar pagos efectivos.';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $batch = max(100, min((int) $this->option('batch'), 5000));

        DatabaseGuard::assertSafeDatabase();
        DB::disableQueryLog();

        $this->info('ESCALL Control — Homologación oficial de 17 tipificaciones y promesas respaldadas');
        $this->line('Modo: '.($dryRun ? 'DRY-RUN (sin escrituras)' : 'ACTUALIZACIÓN EN DESTINO'));

        $codeToId = $dryRun
            ? DB::table('contact_results')->whereIn('code', array_keys(OfficialTypificationCatalog::PALETTE))->pluck('id', 'code')->map(fn ($v) => (int) $v)->all()
            : OfficialTypificationCatalog::syncToDatabase();

        $maxId = (int) (DB::table('interactions')->max('id') ?? 0);
        $lastId = 0;
        $read = 0;
        $updated = 0;
        $unchanged = 0;
        $unmapped = 0;
        $promisesCreated = 0;
        $now = Carbon::now('America/Lima')->toDateTimeString();

        while ($lastId < $maxId) {
            $rows = DB::table('interactions')
                ->where('id', '>', $lastId)
                ->where('id', '<=', $maxId)
                ->where('is_demo', false)
                ->orderBy('id')
                ->limit($batch)
                ->get([
                    'id',
                    'client_id',
                    'advisor_id',
                    'portfolio_id',
                    'contact_result_id',
                    'result_type_raw',
                    'commitment_date_raw',
                    'commitment_amount_raw',
                ]);

            if ($rows->isEmpty()) {
                break;
            }

            $ids = $rows->pluck('id')->all();
            $existingPromises = DB::table('payment_promises')
                ->whereIn('interaction_id', $ids)
                ->pluck('id', 'interaction_id')
                ->all();

            $processor = function () use ($rows, $codeToId, $existingPromises, $dryRun, $now, &$lastId, &$read, &$updated, &$unchanged, &$unmapped, &$promisesCreated): void {
                foreach ($rows as $row) {
                    $lastId = (int) $row->id;
                    $read++;

                    $resolvedCode = OfficialTypificationCatalog::resolveCode($row->result_type_raw);
                    if ($resolvedCode === null) {
                        $unmapped++;
                        continue;
                    }

                    $targetResultId = $codeToId[$resolvedCode] ?? null;
                    if ($targetResultId !== null && (int) $row->contact_result_id !== $targetResultId) {
                        if (! $dryRun) {
                            DB::table('interactions')->where('id', $row->id)->update([
                                'contact_result_id' => $targetResultId,
                                'updated_at' => $now,
                            ]);
                        }
                        $updated++;
                    } else {
                        $unchanged++;
                    }

                    // Promesa respaldada: solo cuando hay compromiso explícito + fecha válida + monto > 0
                    if (
                        ! isset($existingPromises[$row->id])
                        && OfficialTypificationCatalog::isBackedPromise($resolvedCode, $row->result_type_raw)
                        && ! empty($row->commitment_date_raw)
                        && $row->commitment_amount_raw !== null
                        && (float) $row->commitment_amount_raw > 0
                    ) {
                        if (! $dryRun) {
                            DB::table('payment_promises')->insert([
                                'interaction_id' => $row->id,
                                'client_id' => $row->client_id,
                                'advisor_id' => $row->advisor_id,
                                'portfolio_id' => $row->portfolio_id,
                                'promise_date' => (string) $row->commitment_date_raw,
                                'amount' => number_format((float) $row->commitment_amount_raw, 6, '.', ''),
                                'status' => 'pendiente',
                                'source_system' => 'escarperu_production.gestiones_sp',
                                'notes' => 'Compromiso respaldado homologado desde histórico (no constituye pago efectivo).',
                                'is_demo' => false,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ]);
                        }
                        $promisesCreated++;
                    }
                }
            };

            if ($dryRun) {
                $processor();
            } else {
                DB::transaction($processor);
            }

            gc_collect_cycles();
        }

        $this->table(
            ['Métrica', 'Cantidad'],
            [
                ['Gestiones leídas', $read],
                ['Homologadas / actualizadas', $updated],
                ['Sin cambios (ya homologadas)', $unchanged],
                ['Sin equivalencia oficial', $unmapped],
                ['Promesas respaldadas creadas', $promisesCreated],
            ]
        );

        return self::SUCCESS;
    }
}
