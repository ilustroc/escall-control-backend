<?php

namespace App\Console\Commands;

use App\Models\Advisor;
use App\Models\Assignment;
use App\Models\AssignmentPeriod;
use App\Models\Client;
use App\Models\ClientAccount;
use App\Models\Interaction;
use App\Models\PaymentPromise;
use App\Models\Portfolio;
use App\Support\OfficialTypificationCatalog;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GenerateAcademicInteractionsCommand extends Command
{
    protected $signature = 'escall:generate-academic-interactions
        {--per-advisor=15 : Gestiones por asesor académico (15 x 15 = 225)}
        {--seed=2026 : Semilla determinística para idempotencia}
        {--dry-run : Simula sin escribir en base de datos}';

    protected $description = 'Genera 225 gestiones sintéticas de diciembre 2026 (15 por cada uno de los 15 asesores académicos) completamente aisladas de los registros reales.';

    private const OFFICIAL_CODES = [
        'CAN', 'PPC', 'PPM', 'PAR', 'RPP', 'TAT', 'VLL', 'REC', 'REN',
        'MCT', 'FAL', 'NTT', 'HOM', 'DES',
        'GRB', 'ILC', 'NOC',
    ];

    private const PROMISE_CODES = ['PPC', 'PPM', 'PAR'];
    private const NEXT_CALL_CODES = ['VLL', 'TAT', 'RPP'];
    private const CHANNELS = ['call', 'whatsapp', 'call', 'sms', 'call'];

    public function handle(): int
    {
        $perAdvisor = max(1, (int) $this->option('per-advisor'));
        $seed = (int) $this->option('seed');
        $dryRun = (bool) $this->option('dry-run');

        $academicAdvisors = Advisor::where('code', 'like', 'ACAD-%')
            ->where('active', true)
            ->orderBy('code')
            ->get();

        if ($academicAdvisors->isEmpty()) {
            $this->error('No existen asesores académicos (ACAD-%). Ejecute primero: php artisan escall:seed-academic-users');
            return self::FAILURE;
        }

        // Asegurar las 17 tipificaciones oficiales en contact_results
        $codeToId = OfficialTypificationCatalog::syncToDatabase();
        $contactResults = DB::table('contact_results')
            ->whereIn('code', self::OFFICIAL_CODES)
            ->orderBy('weight')
            ->get(['id', 'code', 'name', 'official_contact_type', 'weight'])
            ->values();

        if ($contactResults->count() < 17) {
            $this->error('El catálogo de 17 tipificaciones oficiales está incompleto.');
            return self::FAILURE;
        }

        // Asegurar carteras oficiales
        $portfolios = [];
        foreach (['KP INVEST' => 'KP_INVEST', 'TEC CENTER' => 'TEC_CENTER', 'EXPERTIS' => 'EXPERTIS'] as $name => $code) {
            $portfolios[$name] = Portfolio::firstOrCreate(
                ['code' => $code],
                ['name' => $name, 'active' => true]
            );
        }

        $now = Carbon::now('America/Lima');
        $year = 2026;
        $month = 12;
        $maxDay = ($now->year === 2026 && $now->month === 12)
            ? max(1, min(31, (int) $now->day))
            : 7;

        $period = null;
        if (! $dryRun) {
            $period = AssignmentPeriod::firstOrCreate(
                ['code' => '2026-12-ACAD'],
                [
                    'name' => 'Diciembre 2026 (Escenario Académico)',
                    'start_date' => '2026-12-01',
                    'end_date' => '2026-12-31',
                    'is_active' => true,
                ]
            );
        }

        $createdClients = 0;
        $createdInteractions = 0;
        $skippedInteractions = 0;
        $createdPromises = 0;

        foreach ($academicAdvisors as $advIdx => $adv) {
            $portfolio = $portfolios[$adv->portfolio_name] ?? reset($portfolios);

            for ($i = 0; $i < $perAdvisor; $i++) {
                $seq = $i + 1;
                $fingerprint = hash('sha256', sprintf('acad-dec2026-%d-%s-%02d', $seed, $adv->code, $seq));

                if (Interaction::where('source_fingerprint', $fingerprint)->exists()) {
                    $skippedInteractions++;
                    continue;
                }

                // Cliente y cuenta sintéticos exclusivos del escenario académico (is_demo = true)
                $docNumber = sprintf('ACAD%02d%02d%02d', $advIdx + 1, $seq, $seed % 100);
                $accNumber = sprintf('OP-%s-%02d', $adv->code, $seq);
                $debt = round(350 + (($advIdx * 173 + $seq * 97) % 2400), 2);

                $cr = $contactResults[($advIdx * 5 + $i) % $contactResults->count()];
                $day = 1 + (($advIdx + $i * 2) % $maxDay);
                $hour = 8 + (($advIdx + $i) % 10);
                $minute = ($i * 13 + $advIdx * 7) % 60;
                $managedAt = Carbon::create($year, $month, $day, $hour, $minute, 0, 'America/Lima');
                if ($managedAt->greaterThan($now)) {
                    $managedAt = $now->copy()->subMinutes(15 + $i);
                }

                $isPromise = in_array($cr->code, self::PROMISE_CODES, true);
                $hasNextCall = in_array($cr->code, self::NEXT_CALL_CODES, true);
                $commitDate = $isPromise ? $managedAt->copy()->addDays(2 + ($i % 5))->toDateString() : null;
                $commitAmount = $isPromise ? round($debt * 0.45, 2) : null;
                $nextCallAt = $hasNextCall ? $managedAt->copy()->addDays(1 + ($i % 3))->setTime(10, 30) : null;

                if (! $dryRun) {
                    $client = Client::firstOrCreate(
                        ['document_number' => $docNumber],
                        [
                            'full_name' => sprintf('TITULAR ACADEMICO %s-%02d', $adv->code, $seq),
                            'phone' => '9' . str_pad((string) (70000000 + $advIdx * 100 + $seq), 8, '0', STR_PAD_LEFT),
                        ]
                    );
                    if (! $client->is_demo) {
                        $client->forceFill(['is_demo' => true])->save();
                    }
                    if ($client->wasRecentlyCreated) {
                        $createdClients++;
                    }

                    $account = ClientAccount::firstOrCreate(
                        ['account_number' => $accNumber],
                        [
                            'client_id' => $client->id,
                            'portfolio_id' => $portfolio->id,
                            'entity_name_raw' => $portfolio->name,
                            'total_debt' => $debt,
                        ]
                    );
                    if (! $account->is_demo) {
                        $account->forceFill(['is_demo' => true])->save();
                    }

                    $asg = Assignment::firstOrCreate(
                        [
                            'client_account_id' => $account->id,
                            'assignment_period_id' => $period->id,
                        ],
                        [
                            'advisor_id' => $adv->id,
                            'assigned_at' => '2026-12-01 08:00:00',
                            'status' => 'active',
                        ]
                    );
                    if (property_exists($asg, 'is_demo') || array_key_exists('is_demo', $asg->getAttributes())) {
                        $asg->forceFill(['is_demo' => true])->save();
                    }

                    $interaction = Interaction::create([
                        'source_fingerprint' => $fingerprint,
                        'managed_at' => $managedAt->toDateTimeString(),
                        'client_id' => $client->id,
                        'client_account_id' => $account->id,
                        'advisor_id' => $adv->id,
                        'portfolio_id' => $portfolio->id,
                        'contact_result_id' => $cr->id,
                        'document_number' => $docNumber,
                        'phone' => $client->phone,
                        'channel' => self::CHANNELS[($advIdx + $i) % count(self::CHANNELS)],
                        'duration_seconds' => 40 + (($i * 19 + $advIdx * 11) % 210),
                        'observation' => "Gestión académica diciembre 2026 · {$cr->code} ({$cr->name}) · Peso {$cr->weight}.",
                        'contact_type_raw' => $cr->official_contact_type,
                        'result_type_raw' => $cr->name,
                        'commitment_date_raw' => $commitDate,
                        'commitment_amount_raw' => $commitAmount,
                        'next_call_at' => $nextCallAt?->toDateTimeString(),
                        'advisor_name_raw' => $adv->name,
                        'portfolio_code_raw' => $portfolio->code,
                        'source_system' => 'academic_simulation',
                        'is_valid' => true,
                        'is_demo' => true,
                    ]);

                    if ($isPromise && $commitDate && $commitAmount) {
                        $promise = PaymentPromise::create([
                            'interaction_id' => $interaction->id,
                            'client_id' => $client->id,
                            'advisor_id' => $adv->id,
                            'portfolio_id' => $portfolio->id,
                            'promise_date' => $commitDate,
                            'amount' => $commitAmount,
                            'status' => $commitDate < $now->toDateString()
                                ? PaymentPromise::STATUS_VENCIDA
                                : ($commitDate === $now->toDateString() ? PaymentPromise::STATUS_VENCE_HOY : PaymentPromise::STATUS_PENDIENTE),
                            'notes' => "Promesa académica derivada de {$cr->code}.",
                        ]);
                        $promise->forceFill(['is_demo' => true])->save();
                        $createdPromises++;
                    }
                }

                $createdInteractions++;
            }
        }

        $this->info(sprintf(
            '%s Gestiones académicas dic-2026: %d creadas | %d omitidas | Clientes sintéticos nuevos: %d | Promesas: %d | Asesores: %d',
            $dryRun ? '[DRY-RUN]' : '[OK]',
            $createdInteractions,
            $skippedInteractions,
            $createdClients,
            $createdPromises,
            $academicAdvisors->count()
        ));

        return self::SUCCESS;
    }
}
