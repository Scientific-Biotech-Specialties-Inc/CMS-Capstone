<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SyncContractToMeilisearch;
use App\Models\Contract;
use App\Models\ContractApprovalStatus;
use App\Models\ContractCategory;
use App\Models\Document;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class VendorSyncAndCategoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([SyncContractToMeilisearch::class]);
        config([
            'services.vendor.url'    => 'http://vendor-management/api',
            'services.vendor.secret' => 'test-secret',
            'services.internal.secret' => 'test-secret',
        ]);
    }

    public function test_contract_store_rejects_arbitrary_product_category_and_syncs_vendor_over_http(): void
    {
        ContractCategory::create(['category_name' => 'Equipment Lease', 'is_active' => true]);
        ContractApprovalStatus::firstOrCreate(['status_name' => 'Pending']);
        ContractApprovalStatus::firstOrCreate(['status_name' => 'Draft']);
        DB::table('contract_regions')->insertOrIgnore(['region_name' => 'Luzon']);

        Http::fake([
            '*/internal/verify-token' => Http::response([
                'valid' => true,
                'user'  => [
                    'id'          => 15,
                    'role'        => 'Admin',
                    'department'  => 'Sales & Marketing',
                    'permissions' => ['cms.contracts.create', 'cms.contracts.view'],
                ],
            ]),
            'http://vendor-management/api/internal/vendor-contracts/sync' => Http::response([
                'data' => ['linked' => true, 'vendor_type' => 'partner', 'vendor_id' => 1],
            ], 200),
            'http://notification/api/internal/push' => Http::response([], 201),
        ]);

        Storage::fake(config('filesystems.default', 'local'));
        Storage::disk(config('filesystems.default', 'local'))->put('contracts/documents/test-draft.pdf', "%PDF-1.4\n%%EOF");
        $draftDoc = Document::create([
            'file_name'   => 'test-draft.pdf',
            'file_path'   => 'contracts/documents/test-draft.pdf',
            'file_type'   => 'pdf',
            'file_size'   => 128,
            'uploaded_by' => 15,
            'scan_status' => 'clean',
        ]);

        // Product category ("Anaerobic System") must NOT be auto-created in contract_categories.
        $this->withHeaders(['Authorization' => 'Bearer token'])
            ->postJson('/api/contracts', [
                'bp_name'       => "St. Luke's Medical Center",
                'category'      => 'Anaerobic System',
                'item_code'     => 'ITM-0101',
                'description'   => 'AnaeroGen 2.5L Jar',
                'serial_number' => 'SN-2026-0101',
                'sbu_number'    => 'SBU-004',
                'region'        => 'Luzon',
                'start_date'    => now()->toDateString(),
                'end_date'      => now()->addYear()->toDateString(),
                'document_ids'  => [(string) $draftDoc->getKey()],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['category']);

        $this->assertDatabaseMissing('contract_categories', ['category_name' => 'Anaerobic System']);

        // Valid contract category succeeds and syncs vendor link to vendor-management.
        $res = $this->withHeaders(['Authorization' => 'Bearer token'])
            ->postJson('/api/contracts', [
                'bp_name'       => "St. Luke's Medical Center",
                'category'      => 'Equipment Lease',
                'item_code'     => 'ITM-0101',
                'description'   => 'AnaeroGen 2.5L Jar',
                'serial_number' => 'SN-2026-0101',
                'sbu_number'    => 'SBU-004',
                'region'        => 'Luzon',
                'start_date'    => now()->toDateString(),
                'end_date'      => now()->addYear()->toDateString(),
                'document_ids'  => [(string) $draftDoc->getKey()],
            ])
            ->assertStatus(201);

        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/internal/vendor-contracts/sync')
            && $request['bp_name'] === "St. Luke's Medical Center"
            && (int) $request['contract_id'] === (int) $res->json('data.contract_db_id'));
    }

    public function test_internal_by_ids_returns_decrypted_contract_summaries(): void
    {
        $cat = ContractCategory::create(['category_name' => 'Supply Contract', 'is_active' => true]);
        $pending = ContractApprovalStatus::firstOrCreate(['status_name' => 'Pending']);

        $contract = Contract::create([
            'category_id'        => $cat->category_id,
            'approval_status_id' => $pending->approval_status_id,
            'bp_name'            => "St. Luke's Medical Center",
            'item_code'          => 'ITM-0101',
            'description'        => 'Decrypted Supply Agreement',
            'serial_number'      => 'SN-2026-9991',
            'sbu_number'         => 'SBU-004',
            'start_date'         => '2026-01-01',
            'end_date'           => '2027-01-01',
        ]);

        $this->withHeaders([
            'Accept'            => 'application/json',
            'X-Internal-Secret' => 'test-secret',
        ])->getJson('/api/internal/contracts/by-ids?ids=' . $contract->contract_id)
            ->assertOk()
            ->assertJsonPath('data.0.contract_id', $contract->contract_id)
            ->assertJsonPath('data.0.bp_name', "St. Luke's Medical Center")
            ->assertJsonPath('data.0.description', 'Decrypted Supply Agreement');
    }
}
