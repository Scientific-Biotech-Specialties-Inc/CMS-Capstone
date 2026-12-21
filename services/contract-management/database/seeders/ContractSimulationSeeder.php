<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Faker\Factory as Faker;

class ContractSimulationSeeder extends Seeder
{
    /**
     * Seed 100 active, long-term contracts:
     *  - All contracts last for 1.5 to 4 years into the future.
     *  - Zero expiring contracts so automated email notifications (Brevo free tier)
     *    are not triggered unnecessarily.
     */
    public function run(): void
    {
        $faker = Faker::create();

        // ── 1. Wipe existing contracts ────────────────────────────────────────
        DB::statement('SET FOREIGN_KEY_CHECKS=0;');
        DB::table('contracts')->truncate();
        DB::statement('SET FOREIGN_KEY_CHECKS=1;');

        // ── 2. Lookup table IDs ───────────────────────────────────────────────
        $categoryIds      = DB::table('contract_categories')->pluck('category_id')->toArray();
        $categoryNames    = DB::table('contract_categories')->pluck('category_name', 'category_id')->toArray();
        $defaultValues    = [
            'equipment lease'       => 350000.00,
            'supply contract'       => 250000.00,
            'service agreement'     => 180000.00,
            'equipment maintenance' => 120000.00,
            'field service'         => 95000.00,
            'partnership agreement' => 500000.00,
        ];
        $approvedStatusId = DB::table('contract_approval_statuses')
                              ->where('status_name', 'Approved')
                              ->value('approval_status_id') ?? 2;
        $statusIds        = DB::table('contract_statuses')->pluck('status_id')->toArray();
        $regionIds        = DB::table('contract_regions')->pluck('region_id')->toArray();

        if (empty($categoryIds)) $categoryIds = [1];
        if (empty($statusIds))   $statusIds   = [1];
        if (empty($regionIds))   $regionIds   = [1];

        $now = now();

        // ── 3. Build 100 long-term contracts ──────────────────────────────────
        $rows = [];

        for ($i = 1; $i <= 100; $i++) {
            $itemCode     = 'ITM-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT);
            $serialNumber = 'SN-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT) . '-' . strtoupper($faker->bothify('??##'));

            // Start date: past 6 months to today
            // End date: 1.5 years (+540 days) to 4 years (+1460 days) in the future
            $startDate = $faker->dateTimeBetween('-6 months', 'now')->format('Y-m-d');
            $endDate   = $faker->dateTimeBetween('+18 months', '+48 months')->format('Y-m-d');

            $categoryId = $categoryIds[array_rand($categoryIds)];
            $catKey = mb_strtolower(trim((string) ($categoryNames[$categoryId] ?? '')));
            $baseValue = $defaultValues[$catKey] ?? 150000.00;
            $contractValue = round($baseValue * (rand(80, 140) / 100), -3);

            $rows[] = [
                'category_id'        => $categoryId,
                'approval_status_id' => $approvedStatusId,
                'workflow_status_id' => $statusIds[array_rand($statusIds)],
                'region_id'          => $regionIds[array_rand($regionIds)],
                'bp_name'            => $faker->company(),
                'item_code'          => $itemCode,
                'description'        => $faker->sentence(10),
                'serial_number'      => $serialNumber,
                'sbsi_branch'        => 'Main Office',
                'equipment_name'     => $faker->randomElement(['Sysmex XN-1000 Analyzer', 'Mindray BC-5000 Hematology', 'Cobas c311 Analyzer', null]),
                'brand'              => $faker->randomElement(['Sysmex', 'Mindray', 'Roche', 'Siemens']),
                'model'              => strtoupper($faker->bothify('??-###')),
                'sbu_number'         => 'SBU-' . str_pad((string) rand(1, 10), 3, '0', STR_PAD_LEFT),
                'start_date'         => $startDate,
                'end_date'           => $endDate,
                'contract_value'     => $contractValue,
                'created_by'         => 374,
                'created_at'         => $now->toDateTimeString(),
                'updated_at'         => $now->toDateTimeString(),
            ];
        }

        DB::table('contracts')->insert($rows);

        $this->command->info('Seeded 100 long-term contracts (end dates 1.5 to 4 years out; 0 expiring).');
    }
}
