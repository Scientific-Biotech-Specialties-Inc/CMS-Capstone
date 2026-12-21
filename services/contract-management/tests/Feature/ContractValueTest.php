<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RemoveContractFromMeilisearch;
use App\Jobs\SyncContractToMeilisearch;
use App\Models\Contract;
use App\Models\ContractApprovalStatus;
use App\Models\ContractCategory;
use App\Models\ContractRegion;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ContractValueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([SyncContractToMeilisearch::class, RemoveContractFromMeilisearch::class]);
    }

    private function mockAdminAuth(): void
    {
        Http::fake([
            'http://auth-service:8000/api/internal/verify-token' => Http::response([
                'valid' => true,
                'user'  => [
                    'id'          => 1,
                    'role'        => 'Admin',
                    'department'  => 'Sales & Marketing',
                    'permissions' => ['cms.contracts.view', 'cms.contracts.create', 'cms.contracts.edit'],
                ],
            ], 200),
            'http://auth-service:8000/api/internal/users/batch' => Http::response([
                'data' => [
                    ['id' => 1, 'first_name' => 'Admin', 'last_name' => 'User'],
                ],
            ], 200),
            'http://vendor-management:8000/*' => Http::response(['data' => []], 200),
        ]);
    }

    private function seedLookupTables(): array
    {
        $cat = ContractCategory::firstOrCreate(['category_name' => 'Supply Contract']);
        $region = ContractRegion::firstOrCreate(['region_name' => 'Luzon']);
        ContractApprovalStatus::firstOrCreate(['approval_status_id' => 1, 'status_name' => 'Pending']);
        ContractApprovalStatus::firstOrCreate(['approval_status_id' => 2, 'status_name' => 'Approved']);
        ContractApprovalStatus::firstOrCreate(['approval_status_id' => 4, 'status_name' => 'Draft']);

        return [$cat, $region];
    }

    public function test_store_persists_normalized_contract_value_and_rejects_negative(): void
    {
        $this->mockAdminAuth();
        $this->seedLookupTables();

        $basePayload = [
            'bp_name'       => 'Acme Biotech',
            'category'      => 'Supply Contract',
            'item_code'     => 'ITM-CV-001',
            'description'   => 'Reagent Supply',
            'serial_number' => 'SN-CV-001',
            'sbu_number'    => 'SBU-01',
            'region'        => 'Luzon',
            'start_date'    => '2026-01-01',
            'end_date'      => '2027-01-01',
            'document_ids'  => [$this->createDraftPdf(1)],
        ];

        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->postJson('/api/contracts', array_merge($basePayload, ['contract_value' => -500]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['contract_value']);

        $created = $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->postJson('/api/contracts', array_merge($basePayload, ['contract_value' => '₱ 250,000.50']))
            ->assertStatus(201);

        $contractId = $created->json('data.contract_db_id')
            ?? $created->json('data.contract_id')
            ?? $created->json('contract_id');
        $this->assertNotNull($contractId);
        $this->assertEquals(250000.50, (float) Contract::findOrFail($contractId)->contract_value);
    }

    public function test_update_updates_contract_value_only_when_key_present_and_rejects_negative(): void
    {
        $this->mockAdminAuth();
        [$cat, $region] = $this->seedLookupTables();

        $contract = Contract::create([
            'category_id'        => $cat->category_id,
            'approval_status_id' => 1,
            'bp_name'            => 'Partner Alpha',
            'item_code'          => 'ITM-CV-002',
            'description'        => 'Initial Desc',
            'serial_number'      => 'SN-CV-002',
            'sbu_number'         => 'SBU-01',
            'region_id'          => $region->region_id,
            'start_date'         => '2026-01-01',
            'end_date'           => '2027-01-01',
            'contract_value'     => 180000.00,
            'created_by'         => 1,
        ]);

        $payload = [
            'bp_name'       => 'Partner Alpha',
            'category'      => 'Supply Contract',
            'item_code'     => 'ITM-CV-002',
            'description'   => 'Updated Desc',
            'serial_number' => 'SN-CV-002',
            'sbu_number'    => 'SBU-01',
            'region'        => 'Luzon',
            'start_date'    => '2026-01-01',
            'end_date'      => '2027-01-01',
        ];

        // Omitting contract_value preserves existing value
        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->putJson("/api/contracts/{$contract->contract_id}", $payload)
            ->assertOk();
        $this->assertEquals(180000.00, (float) $contract->fresh()->contract_value);

        // Negative rejected
        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->putJson("/api/contracts/{$contract->contract_id}", array_merge($payload, ['contract_value' => -1]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['contract_value']);

        // Positive updates value
        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->putJson("/api/contracts/{$contract->contract_id}", array_merge($payload, ['contract_value' => 420000]))
            ->assertOk();
        $this->assertEquals(420000.00, (float) $contract->fresh()->contract_value);
    }

    public function test_backfill_migration_populates_null_and_zero_without_overwriting_positive(): void
    {
        [$supplyCat, $region] = $this->seedLookupTables();
        $leaseCat = ContractCategory::firstOrCreate(['category_name' => 'Equipment Lease']);

        $nullContract = Contract::create([
            'category_id'        => $supplyCat->category_id,
            'approval_status_id' => 2,
            'bp_name'            => 'Legacy Null',
            'item_code'          => 'ITM-CV-003',
            'description'        => 'Legacy null value',
            'serial_number'      => 'SN-CV-003',
            'sbu_number'         => 'SBU-01',
            'region_id'          => $region->region_id,
            'start_date'         => '2026-01-01',
            'end_date'           => '2027-01-01',
            'contract_value'     => null,
            'created_by'         => 1,
        ]);

        $zeroContract = Contract::create([
            'category_id'        => $leaseCat->category_id,
            'approval_status_id' => 2,
            'bp_name'            => 'Legacy Zero',
            'item_code'          => 'ITM-CV-004',
            'description'        => 'Legacy zero value',
            'serial_number'      => 'SN-CV-004',
            'sbu_number'         => 'SBU-01',
            'region_id'          => $region->region_id,
            'start_date'         => '2026-01-01',
            'end_date'           => '2027-01-01',
            'contract_value'     => 0,
            'created_by'         => 1,
        ]);

        $existingContract = Contract::create([
            'category_id'        => $leaseCat->category_id,
            'approval_status_id' => 2,
            'bp_name'            => 'Existing Positive',
            'item_code'          => 'ITM-CV-005',
            'description'        => 'Positive value',
            'serial_number'      => 'SN-CV-005',
            'sbu_number'         => 'SBU-01',
            'region_id'          => $region->region_id,
            'start_date'         => '2026-01-01',
            'end_date'           => '2027-01-01',
            'contract_value'     => 999999.00,
            'created_by'         => 1,
        ]);

        $migration = require database_path('migrations/2026_12_21_000001_backfill_default_contract_values.php');
        $migration->up();

        $this->assertEquals(250000.00, (float) $nullContract->fresh()->contract_value);
        $this->assertEquals(350000.00, (float) $zeroContract->fresh()->contract_value);
        $this->assertEquals(999999.00, (float) $existingContract->fresh()->contract_value);
    }
}
