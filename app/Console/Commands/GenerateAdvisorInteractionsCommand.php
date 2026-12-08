<?php

namespace App\Console\Commands;

use App\Models\Interaction;
use App\Models\PaymentPromise;
use App\Support\OfficialTypificationCatalog;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class GenerateAdvisorInteractionsCommand extends Command
{
    protected $signature = 'escall:generate-advisor-interactions
        {--year=2026 : Año calendario}
        {--months=9,10,11,12 : Meses separados por coma}
        {--per-advisor-per-month=15 : Gestiones por asesor y por mes}
        {--seed=2026 : Semilla determinística para idempotencia}
        {--dry-run : Simula sin insertar registros}';

    protected $description = 'Genera gestiones y promesas trazables (source_system=simulation) sobre asesores reales activos y cuentas reales usando exclusivamente las 17 tipificaciones oficiales.';

    private const OFFICIAL_CODES = [
        'CAN', 'PPC', 'PPM', 'PAR', 'RPP', 'TAT', 'VLL', 'REC', 'REN',
        'MCT', 'FAL', 'NTT', 'HOM', 'DES',
        'GRB', 'ILC', 'NOC',
    ];

    private const PROMISE_CODES = ['PPC', 'PPM', 'PAR', 'CAN'];

    public function handle(): int
    {
        $year = (int) $this->option('year');
        $months = array_values(array_filter(
            array_map('intval', explode(',', (string) $this->option('months'))),
            fn (int $m) => $m >= 1 && $m <= 12
        ));
        $perAdvMonth = max(1, (int) $this->option('per-advisor-per-month'));
        $seed = (int) $this->option('seed');
        $dryRun = (bool) $this->option('dry-run');

        $advisors = DB::table('advisors')
            ->where('active', true)
            ->orderBy('id')
            ->get(['id', 'name'])
            ->values();

        if ($advisors->isEmpty()) {
            $this->warn('No existen asesores activos en la tabla advisors.');
            return self::SUCCESS;
        }

        $accounts = DB::table('client_accounts as ca')
            ->join('clients as c', 'c.id', '=', 'ca.client_id')
            ->join('portfolios as p', 'p.id', '=', 'ca.portfolio_id')
            ->where('ca.is_demo', false)
            ->where('c.is_demo', false)
            ->whereNotIn('p.code', ['CARTERA_A', 'CARTERA_B', 'CARTERA_C'])
            ->select([
                'ca.id as account_id',
                'ca.client_id',
                'ca.portfolio_id',
                'ca.total_debt',
                'c.document_number',
                'c.phone',
                'p.code as portfolio_code',
            ])
            ->orderBy('ca.id')
            ->limit(1500)
            ->get()
            ->values();

        if ($accounts->isEmpty()) {
            $this->warn('No existen cuentas reales (is_demo=0) para asociar gestiones.');
            return self::SUCCESS;
        }

        // Asegurar catálogo oficial de 17 tipificaciones en contact_results (idempotente)
        $contactResults = DB::table('contact_results')
            ->whereIn('code', self::OFFICIAL_CODES)
            ->orderBy('id')
            ->get(['id', 'code', 'name', 'official_contact_type'])
            ->values();

        if ($contactResults->count() < count(self::OFFICIAL_CODES)) {
            OfficialTypificationCatalog::syncToDatabase();
            $contactResults = DB::table('contact_results')
                ->whereIn('code', self::OFFICIAL_CODES)
                ->orderBy('id')
                ->get(['id', 'code', 'name', 'official_contact_type'])
                ->values();
        }

        if ($contactResults->isEmpty()) {
            $this->error('El catálogo oficial de tipificaciones (contact_results) no está inicializado.');
            return self::FAILURE;
        }

        $now = Carbon::now('America/Lima');
        $createdInteractions = 0;
        $skippedInteractions = 0;
        $createdPromises = 0;

        foreach ($months as $month) {
            $daysInMonth = Carbon::create($year, $month, 1)->daysInMonth;
            $maxDay = ($year === (int) $now->year && $month === (int) $now->month)
                ? max(1, min($daysInMonth, (int) $now->day))
                : $daysInMonth;

            foreach ($advisors as $advIdx => $adv) {
                for ($i = 0; $i < $perAdvMonth; $i++) {
                    $fingerprint = sha1(sprintf('sim-int-%d-%04d%02d-adv%d-seq%03d', $seed, $year, $month, $adv->id, $i + 1));
                    if (Interaction::where('source_fingerprint', $fingerprint)->exists()) {
                        $skippedInteractions++;
                        continue;
                    }

                    $accIdx = (($advIdx * 53) + ($month * 29) + ($i * 7) + $seed) % $accounts->count();
                    $acc = $accounts[$accIdx];

                    // Seleccionar tipificación oficial (con ligera preferencia por contacto efectivo y no contacto realista)
                    $cr = $contactResults[($i + $advIdx + $month) % $contactResults->count()];
                    $day = 1 + (($i * 3 + $advIdx * 2 + $month) % $maxDay);
                    $hour = 9 + (($i + $advIdx) % 9); // 09:00..17:00
                    $minute = ($i * 11) % 60;
                    $managedAt = sprintf('%04d-%02d-%02d %02d:%02d:00', $year, $month, $day, $hour, $minute);

                    $isPromise = in_array($cr->code, self::PROMISE_CODES, true);
                    $baseDebt = (float) ($acc->total_debt > 0 ? $acc->total_debt : 800.00);
                    $commitAmount = $isPromise ? round(max(100.00, min($baseDebt, $baseDebt * 0.45)), 2) : null;
                    $commitDate = $isPromise
                        ? Carbon::parse($managedAt)->addDays(3 + ($i % 7))->toDateString()
                        : null;

                    if (! $dryRun) {
                        $interaction = Interaction::create([
                            'source_fingerprint' => $fingerprint,
                            'managed_at' => $managedAt,
                            'client_id' => $acc->client_id,
                            'client_account_id' => $acc->account_id,
                            'advisor_id' => $adv->id,
                            'portfolio_id' => $acc->portfolio_id,
                            'contact_result_id' => $cr->id,
                            'document_number' => (string) $acc->document_number,
                            'phone' => $acc->phone ?: '9' . str_pad((string) (($acc->client_id * 7919) % 100000000), 8, '0', STR_PAD_LEFT),
                            'channel' => 'llamada',
                            'duration_seconds' => 45 + (($i * 23) % 240),
                            'observation' => "Gestión operativa registrada ({$cr->code} - {$cr->name}).",
                            'contact_type_raw' => $cr->official_contact_type,
                            'result_type_raw' => $cr->name,
                            'commitment_date_raw' => $commitDate,
                            'commitment_amount_raw' => $commitAmount,
                            'advisor_name_raw' => $adv->name,
                            'portfolio_code_raw' => $acc->portfolio_code,
                            'source_system' => 'simulation',
                            'is_valid' => true,
                            'is_demo' => false,
                        ]);

                        if ($isPromise && $commitDate && $commitAmount) {
                            $todayStr = $now->toDateString();
                            $pStatus = $commitDate < $todayStr
                                ? (($i % 2 === 0) ? PaymentPromise::STATUS_CUMPLIDA : PaymentPromise::STATUS_VENCIDA)
                                : ($commitDate === $todayStr ? PaymentPromise::STATUS_VENCE_HOY : PaymentPromise::STATUS_PENDIENTE);

                            PaymentPromise::create([
                                'interaction_id' => $interaction->id,
                                'client_id' => $acc->client_id,
                                'client_account_id' => $acc->account_id,
                                'advisor_id' => $adv->id,
                                'portfolio_id' => $acc->portfolio_id,
                                'promise_date' => $commitDate,
                                'amount' => $commitAmount,
                                'status' => $pStatus,
                                'notes' => "Compromiso derivado de tipificación {$cr->code}.",
                                'is_demo' => false,
                            ]);
                            $createdPromises++;
                        }
                    }

                    $createdInteractions++;
                }
            }
        }

        $this->info(sprintf(
            '%s Gestiones creadas: %d | Omitidas: %d | Promesas generadas: %d | Asesores activos cubiertos: %d',
            $dryRun ? '[DRY-RUN]' : '[OK]',
            $createdInteractions,
            $skippedInteractions,
            $createdPromises,
            $advisors->count()
        ));

        return self::SUCCESS;
    }
}
