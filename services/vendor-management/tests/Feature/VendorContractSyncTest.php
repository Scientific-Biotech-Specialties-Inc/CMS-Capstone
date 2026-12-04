<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\BusinessPartner;
use App\Models\Supplier;
use App\Models\VendorContractAssociation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

final class VendorContractSyncTest extends TestCase
{
    use RefreshDatabase;

    private function internalHeaders(): array
    {
        $secret = (string) (config('services.internal.secret') ?: env('INTERNAL_SERVICE_SECRET', 'test-secret'));
        config(['services.internal.secret' => $secret]);

        return [
            'Accept'            => 'application/json',
            'X-Internal-Secret' => $secret,
        ];
    }

    public function test_internal_sync_links_partner_case_insensitively_and_deletes_cleanly(): void
    {
        $partner = BusinessPartner::create([
            'bp_code'      => 'BP-1001',
            'partner_name' => "St. Luke's Medical Center",
            'status'       => 'Active',
        ]);

        $this->withHeaders($this->internalHeaders())
            ->postJson('/api/internal/vendor-contracts/sync', [
                'contract_id' => 111,
                'bp_name'     => "  st. luke's medical center ",
                'attached_by' => 7,
            ])
            ->assertOk()
            ->assertJsonPath('data.linked', true)
            ->assertJsonPath('data.vendor_type', 'partner')
            ->assertJsonPath('data.vendor_id', $partner->partner_id);

        $this->assertDatabaseHas('vendor_contract_associations', [
            'vendor_type' => 'partner',
            'vendor_id'   => $partner->partner_id,
            'contract_id' => 111,
            'attached_by' => 7,
        ]);

        $this->withHeaders($this->internalHeaders())
            ->deleteJson('/api/internal/vendor-contracts/111')
            ->assertOk()
            ->assertJsonPath('data.deleted', 1);

        $this->assertDatabaseMissing('vendor_contract_associations', ['contract_id' => 111]);
    }

    public function test_partner_contracts_endpoint_hydrates_from_contract_service_in_split_db_mode(): void
    {
        config([
            'services.contract.url'    => 'http://contract-management/api',
            'services.contract.secret' => 'test-secret',
            'services.internal.secret' => 'test-secret',
        ]);

        $partner = BusinessPartner::create([
            'bp_code'      => 'BP-1001',
            'partner_name' => "St. Luke's Medical Center",
            'status'       => 'Active',
        ]);

        VendorContractAssociation::create([
            'vendor_type' => 'partner',
            'vendor_id'   => $partner->partner_id,
            'contract_id' => 112,
            'attached_by' => null,
        ]);

        // Simulate split-DB production where vendor_management DB has no `contracts` table.
        Schema::dropIfExists('contracts');

        Http::fake([
            'http://auth-service:8000/api/internal/verify-token' => Http::response([
                'valid' => true,
                'user'  => [
                    'id'          => 10,
                    'role'        => 'Admin',
                    'permissions' => ['cms.partners.view'],
                    'department'  => 'Sales & Marketing',
                ],
            ]),
            'http://contract-management/api/internal/contracts/by-ids*' => Http::response([
                'data' => [
                    [
                        'contract_id'   => 112,
                        'contract_code' => 'CTR-6BO6CG',
                        'bp_name'       => "St. Luke's Medical Center",
                        'description'   => 'Supply of laboratory reagents',
                        'start_date'    => '2026-01-01',
                        'end_date'      => now()->addYear()->toDateString(),
                    ],
                ],
            ]),
        ]);

        $this->withHeaders(['Authorization' => 'Bearer token'])
            ->getJson("/api/partners/{$partner->partner_id}/contracts")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.contract.contract_code', 'CTR-6BO6CG')
            ->assertJsonPath('data.0.contract.bp_name', "St. Luke's Medical Center")
            ->assertJsonPath('data.0.engagement_status', 'active');
    }

    public function test_internal_sync_falls_back_to_matching_supplier(): void
    {
        $supplier = Supplier::create([
            'supplier_name' => 'Shimadzu Philippines Corporation',
            'status'        => 'Active',
        ]);

        $this->withHeaders($this->internalHeaders())
            ->postJson('/api/internal/vendor-contracts/sync', [
                'contract_id' => 205,
                'bp_name'     => 'Shimadzu Philippines Corporation',
            ])
            ->assertOk()
            ->assertJsonPath('data.linked', true)
            ->assertJsonPath('data.vendor_type', 'supplier')
            ->assertJsonPath('data.vendor_id', $supplier->supplier_id);
    }
}
