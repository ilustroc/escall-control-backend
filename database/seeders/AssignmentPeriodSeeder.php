<?php

namespace Database\Seeders;

use App\Models\AssignmentPeriod;
use Illuminate\Database\Seeder;

class AssignmentPeriodSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $periods = [
            [
                'code' => '202608',
                'name' => 'Agosto 2026',
                'start_date' => '2026-08-01',
                'end_date' => '2026-08-31',
                'is_active' => true,
            ],
            [
                'code' => '202609',
                'name' => 'Septiembre 2026',
                'start_date' => '2026-09-01',
                'end_date' => '2026-09-30',
                'is_active' => true,
            ],
            [
                'code' => '202610',
                'name' => 'Octubre 2026',
                'start_date' => '2026-10-01',
                'end_date' => '2026-10-31',
                'is_active' => true,
            ],
            [
                'code' => '202611',
                'name' => 'Noviembre 2026',
                'start_date' => '2026-11-01',
                'end_date' => '2026-11-30',
                'is_active' => true,
            ],
        ];

        foreach ($periods as $p) {
            AssignmentPeriod::updateOrCreate(['code' => $p['code']], $p);
        }
    }
}
