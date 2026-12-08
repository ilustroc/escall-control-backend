<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\AdvisorAndUserSeeder;
use Database\Seeders\ContactCatalogSeeder;
use Database\Seeders\PortfolioSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PerformanceVolumeTest extends TestCase
{
    use RefreshDatabase;

    public function test_synthetic_production_volume_latency_and_query_plans(): void
    {
        if (! getenv('ESCALL_VOLUME_TEST')) {
            $this->markTestSkipped('Run with ESCALL_VOLUME_TEST=1 on isolated SQLite testing database.');
        }
        $this->assertSame('sqlite', DB::getDriverName());
        $this->seed([RoleSeeder::class, ContactCatalogSeeder::class, AdvisorAndUserSeeder::class, PortfolioSeeder::class]);
        $advisorId = DB::table('advisors')->value('id');
        $portfolioId = DB::table('portfolios')->value('id');
        $resultId = DB::table('contact_results')->value('id');
        $periodId = DB::table('assignment_periods')->insertGetId([
            'code' => '202612', 'name' => 'Synthetic', 'start_date' => '2026-12-01', 'end_date' => '2026-12-31', 'is_active' => true,
        ]);
        $this->bulk('clients', 136800, fn ($id) => ['id' => $id, 'document_number' => 'SYN'.$id, 'full_name' => 'Synthetic '.$id, 'is_demo' => false]);
        $this->bulk('client_accounts', 133396, fn ($id) => ['id' => $id, 'client_id' => $id, 'portfolio_id' => $portfolioId, 'account_number' => 'SYN'.$id, 'total_debt' => 100, 'is_demo' => false]);
        $this->bulk('assignments', 133396, fn ($id) => ['client_account_id' => $id, 'assignment_period_id' => $periodId, 'advisor_id' => $advisorId, 'assigned_at' => '2026-12-01', 'is_demo' => false]);
        $this->bulk('interactions', 120677, fn ($id) => [
            'source_fingerprint' => hash('sha256', (string) $id), 'client_id' => $id,
            'advisor_id' => $advisorId, 'portfolio_id' => $portfolioId, 'contact_result_id' => $resultId,
            'document_number' => 'SYN'.$id, 'managed_at' => '2026-12-07 10:00:00', 'is_demo' => false,
        ]);
        Hash::driver()->setRounds(12);
        $user = User::create(['name' => 'Synthetic Admin', 'email' => 'volume@example.test', 'password' => Hash::make('SyntheticPassword!', ['rounds' => 12]), 'role_id' => Role::where('name', Role::ADMIN)->value('id'), 'active' => true]);
        $started = microtime(true);
        $login = $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'SyntheticPassword!']);
        $loginMs = round((microtime(true) - $started) * 1000, 2);
        $login->assertOk();
        Hash::driver()->setRounds(4);
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            if (str_starts_with(strtolower($query->sql), 'select')) {
                $queries[] = [$query->sql, $query->bindings];
            }
        });
        $started = microtime(true);
        $dashboard = $this->withToken($login->json('token'))->getJson('/api/dashboard/kpis?period=202612&include_demo=0');
        $dashboardMs = round((microtime(true) - $started) * 1000, 2);
        $dashboard->assertOk()->assertJsonPath('data.totalRegisteredClients', 136800)->assertJsonPath('data.totalAssignedAccounts', 133396)->assertJsonPath('data.totalInteractions', 120677);
        $captured = $queries;
        $plans = [];
        foreach ($captured as [$sql, $bindings]) {
            foreach (DB::select('EXPLAIN QUERY PLAN '.$sql, $bindings) as $row) {
                $plans[] = $row->detail;
            }
        }
        $endpointTimes = [];
        foreach (['/api/advisors/performance', '/api/interactions?per_page=25', '/api/notifications'] as $endpoint) {
            $started = microtime(true);
            $this->withToken($login->json('token'))->getJson($endpoint)->assertOk();
            $endpointTimes[$endpoint] = round((microtime(true) - $started) * 1000, 2);
        }
        $this->app->instance('env', 'production');
        $this->withToken($login->json('token'))->getJson('/api/dashboard/kpis?period=202612&include_demo=0')->assertOk();
        $started = microtime(true);
        $this->withToken($login->json('token'))->getJson('/api/dashboard/kpis?period=202612&include_demo=0')->assertOk();
        $warmMs = round((microtime(true) - $started) * 1000, 2);
        $this->app->instance('env', 'testing');
        fwrite(STDOUT, json_encode(['engine' => 'SQLite isolated synthetic', 'clients' => 136800, 'accounts' => 133396, 'interactions' => 120677, 'bcrypt_rounds' => 12, 'login_ms' => $loginMs, 'dashboard_cold_ms' => $dashboardMs, 'dashboard_cached_ms' => $warmMs, 'endpoint_ms' => $endpointTimes, 'dashboard_selects' => count($captured), 'peak_mb' => round(memory_get_peak_usage(true) / 1048576, 1), 'indexed_plan_steps' => count(array_filter($plans, fn ($plan) => str_contains($plan, 'INDEX')))]).PHP_EOL);
    }

    private function bulk(string $table, int $count, callable $row): void
    {
        for ($offset = 1; $offset <= $count; $offset += 400) {
            $batch = [];
            for ($i = $offset; $i <= min($count, $offset + 399); $i++) {
                $batch[] = $row($i + 1000000);
            }
            DB::table($table)->insert($batch);
        }
    }
}
