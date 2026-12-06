<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RemoveContractFromMeilisearch;
use App\Jobs\SyncContractToMeilisearch;
use App\Models\Contract;
use App\Models\ContractApprovalStatus;
use App\Models\ContractCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DuplicateSerialNumberTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([SyncContractToMeilisearch::class, RemoveContractFromMeilisearch::class]);
        DB::table('contract_regions')->insertOrIgnore(['region_name' => 'Luzon']);
        ContractApprovalStatus::firstOrCreate(['status_name' => 'Pending']);
        ContractApprovalStatus::firstOrCreate(['status_name' => 'Approved']);
        ContractCategory::firstOrCreate(['category_name' => 'Service Agreement'], ['is_active' => true]);
    }

    private function fakeAuth(): void
    {
        Http::fake([
            'http://auth-service:8000/api/internal/verify-token' => Http::response([
                'valid' => true,
                'user' => [
                    'id' => 42,
                    'email' => 'sales@sbsi.com',
                    'first_name' => 'Sales',
                    'last_name' => 'User',
                    'role' => 'Admin',
                    'permissions' => ['cms.contracts.view', 'cms.contracts.create', 'cms.contracts.edit'],
                    'department' => 'Sales & Marketing',
                ],
            ], 200),
            'http://notification:8000/api/internal/push' => Http::response(['success' => true], 201),
            'http://vendor-management:8000/*' => Http::response(['data' => []], 200),
        ]);
    }

    private function payload(array $overrides = [], bool $withDraftPdf = true): array
    {
        $base = [
            'bp_name' => 'Acme Biotech Corp',
            'category' => 'Service Agreement',
            'item_code' => 'ITM-0041',
            'description' => 'PRS product contract',
            'serial_number' => 'SN-2026-0041',
            'sbu_number' => 'SBU-001',
            'region' => 'Luzon',
            'start_date' => '2026-01-01',
            'end_date' => '2027-01-01',
        ];

        if ($withDraftPdf && !array_key_exists('document_ids', $overrides)) {
            $base['document_ids'] = [$this->createDraftPdf()];
        }

        return array_merge($base, $overrides);
    }

    public function test_can_create_multiple_contracts_with_the_same_serial_number(): void
    {
        $this->fakeAuth();

        $first = $this->withToken('test-token')
            ->postJson('/api/contracts', $this->payload(['serial_number' => 'SN-2026-0041']));

        $first->assertStatus(201);

        $second = $this->withToken('test-token')
            ->postJson('/api/contracts', $this->payload([
                'serial_number' => 'SN-2026-0041',
                'description' => 'Second contract with same PRS serial number',
            ]));

        $second->assertStatus(201);

        $this->assertSame(2, Contract::where('serial_number', 'SN-2026-0041')->count());
    }

    public function test_can_update_contract_to_an_already_used_serial_number(): void
    {
        $this->fakeAuth();

        $first = $this->withToken('test-token')
            ->postJson('/api/contracts', $this->payload(['serial_number' => 'SN-2026-0041']));
        $first->assertStatus(201);

        $second = $this->withToken('test-token')
            ->postJson('/api/contracts', $this->payload(['serial_number' => 'SN-2026-0042']));
        $second->assertStatus(201);

        $secondId = $second->json('data.contract_db_id')
            ?? $second->json('data.contract_id')
            ?? $second->json('contract_id');

        $update = $this->withToken('test-token')
            ->putJson("/api/contracts/{$secondId}", $this->payload(['serial_number' => 'SN-2026-0041'], false));

        $update->assertStatus(200);
        $this->assertSame(2, Contract::where('serial_number', 'SN-2026-0041')->count());
    }
}
