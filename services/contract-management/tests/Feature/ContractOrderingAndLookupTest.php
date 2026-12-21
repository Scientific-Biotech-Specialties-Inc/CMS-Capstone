<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\ContractAmendment;
use App\Models\ContractApprovalStatus;
use App\Models\ContractCategory;
use App\Models\ContractRegion;
use App\Models\ContractStatus;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ContractOrderingAndLookupTest extends TestCase
{
    use RefreshDatabase;

    private function mockAdminAuth(): void
    {
        Http::fake([
            'http://auth-service:8000/api/internal/verify-token' => Http::response([
                'valid' => true,
                'user'  => [
                    'id'          => 1,
                    'role'        => 'Admin',
                    'department'  => 'Sales & Marketing',
                    'permissions' => ['cms.contracts.view', 'cms.contracts.create', 'cms.contracts.approve'],
                ],
            ], 200),
            'http://auth-service:8000/api/internal/users/batch' => Http::response([
                'data' => [
                    ['id' => 1, 'first_name' => 'Admin', 'last_name' => 'User'],
                ],
            ], 200),
        ]);
    }

    public function test_contracts_and_requests_order_newly_created_first_and_support_sort_dir_asc(): void
    {
        $this->mockAdminAuth();

        $cat = ContractCategory::firstOrCreate(['category_name' => 'Service Agreement']);
        $region = ContractRegion::firstOrCreate(['region_name' => 'Luzon']);
        $draft = ContractApprovalStatus::firstOrCreate(['approval_status_id' => 4, 'status_name' => 'Draft']);
        $pending = ContractApprovalStatus::firstOrCreate(['approval_status_id' => 1, 'status_name' => 'Pending']);
        $rejected = ContractApprovalStatus::firstOrCreate(['approval_status_id' => 3, 'status_name' => 'Rejected']);
        $approved = ContractApprovalStatus::firstOrCreate(['approval_status_id' => 2, 'status_name' => 'Approved']);
        $sbsi = ContractStatus::firstOrCreate(['status_name' => 'SBSI Review', 'color_code' => '#F59E0B']);
        $notarized = ContractStatus::firstOrCreate(['status_name' => 'Notarized PDF', 'color_code' => '#10B981']);

        $oldest = Contract::create([
            'category_id' => $cat->category_id,
            'approval_status_id' => $approved->approval_status_id,
            'workflow_status_id' => $notarized->status_id,
            'bp_name' => 'First Legacy Corp',
            'item_code' => 'ITM-001',
            'description' => 'Oldest',
            'serial_number' => 'SN-001',
            'sbu_number' => 'SBU-1',
            'region_id' => $region->region_id,
            'start_date' => '2026-01-01',
            'end_date' => '2027-01-01',
            'created_by' => 1,
        ]);
        Contract::whereKey($oldest->contract_id)->update(['created_at' => now()->subDays(5)]);

        $middle = Contract::create([
            'category_id' => $cat->category_id,
            'approval_status_id' => $rejected->approval_status_id,
            'bp_name' => 'Second Rejected Corp',
            'item_code' => 'ITM-002',
            'description' => 'Middle',
            'serial_number' => 'SN-002',
            'sbu_number' => 'SBU-2',
            'region_id' => $region->region_id,
            'start_date' => '2026-01-01',
            'end_date' => '2027-01-01',
            'created_by' => 1,
        ]);
        Contract::whereKey($middle->contract_id)->update(['created_at' => now()->subDays(2)]);

        $newest = Contract::create([
            'category_id' => $cat->category_id,
            'approval_status_id' => $pending->approval_status_id,
            'workflow_status_id' => $sbsi->status_id,
            'bp_name' => 'Newest Submitted Corp',
            'item_code' => 'ITM-003',
            'description' => 'Newest',
            'serial_number' => 'SN-003',
            'sbu_number' => 'SBU-3',
            'region_id' => $region->region_id,
            'start_date' => '2026-01-01',
            'end_date' => '2027-01-01',
            'created_by' => 1,
        ]);
        Contract::whereKey($newest->contract_id)->update(['created_at' => now()]);

        // Default desc: newest created always first regardless of status
        $descRes = $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->getJson('/api/contracts')
            ->assertOk();
        $descNames = array_column($descRes->json('data'), 'bp_name');
        $this->assertSame(['Newest Submitted Corp', 'Second Rejected Corp', 'First Legacy Corp'], $descNames);

        // Explicit asc: oldest created first
        $ascRes = $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->getJson('/api/contracts?sort_dir=asc')
            ->assertOk();
        $ascNames = array_column($ascRes->json('data'), 'bp_name');
        $this->assertSame(['First Legacy Corp', 'Second Rejected Corp', 'Newest Submitted Corp'], $ascNames);

        // workflow_status filter works explicitly
        $wfRes = $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->getJson('/api/contracts?workflow_status=SBSI+Review')
            ->assertOk();
        $this->assertSame(['Newest Submitted Corp'], array_column($wfRes->json('data'), 'bp_name'));

        // Contract requests default newest first (Pending before Rejected since Pending is newest), reversible with sort_dir=asc
        $reqDesc = $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->getJson('/api/contract-requests')
            ->assertOk();
        $this->assertSame(['Newest Submitted Corp', 'Second Rejected Corp'], array_column($reqDesc->json('data'), 'bp_name'));

        $reqAsc = $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->getJson('/api/contract-requests?sort_dir=asc')
            ->assertOk();
        $this->assertSame(['Second Rejected Corp', 'Newest Submitted Corp'], array_column($reqAsc->json('data'), 'bp_name'));
    }

    public function test_lookups_follow_workflow_hierarchy(): void
    {
        $this->mockAdminAuth();

        foreach (['Rejected', 'Approved', 'Draft', 'Pending'] as $statusName) {
            ContractApprovalStatus::firstOrCreate(['status_name' => $statusName]);
        }

        foreach ([
            ['Notarized PDF', '#10B981'],
            ['For Signing', '#252578'],
            ['Client Review', '#2E85D8'],
            ['Signed', '#10B981'],
            ['SBSI Review', '#F59E0B'],
        ] as [$name, $color]) {
            ContractStatus::firstOrCreate(['status_name' => $name], ['color_code' => $color]);
        }

        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->getJson('/api/lookups/approval-statuses')
            ->assertOk()
            ->assertExactJson([
                'data' => ['Draft', 'Pending', 'Approved', 'Rejected'],
            ]);

        $wf = $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->getJson('/api/lookups/workflow-statuses')
            ->assertOk();
        $this->assertSame(
            ['SBSI Review', 'Client Review', 'For Signing', 'Signed', 'Notarized PDF'],
            array_column($wf->json('data'), 'status_name')
        );
    }

    public function test_amendments_expose_created_at_and_respect_sort_dir(): void
    {
        $this->mockAdminAuth();

        $cat = ContractCategory::firstOrCreate(['category_name' => 'Service Agreement']);
        $region = ContractRegion::firstOrCreate(['region_name' => 'Luzon']);
        $approved = ContractApprovalStatus::firstOrCreate(['approval_status_id' => 2, 'status_name' => 'Approved']);

        $contract = Contract::create([
            'category_id' => $cat->category_id,
            'approval_status_id' => $approved->approval_status_id,
            'bp_name' => 'Client Co',
            'item_code' => 'ITM-10',
            'description' => 'Desc',
            'serial_number' => 'SN-10',
            'sbu_number' => 'SBU-10',
            'region_id' => $region->region_id,
            'start_date' => '2026-01-01',
            'end_date' => '2027-01-01',
            'created_by' => 1,
        ]);

        $a1 = ContractAmendment::create([
            'contract_id' => $contract->contract_id,
            'bp_name' => 'Old Amendment Co',
            'category' => 'Service Agreement',
            'item_code' => 'ITM-10',
            'description' => 'Old',
            'serial_number' => 'SN-10',
            'sbu_number' => 'SBU-10',
            'region' => 'Luzon',
            'start_date' => '2026-01-01',
            'end_date' => '2027-01-01',
            'reason' => 'First',
            'status' => 'Approved',
            'request_date' => now()->subDays(2),
            'version' => 2,
            'created_by' => 1,
        ]);
        ContractAmendment::whereKey($a1->amendment_id)->update(['created_at' => now()->subDays(2)]);

        $a2 = ContractAmendment::create([
            'contract_id' => $contract->contract_id,
            'bp_name' => 'New Amendment Co',
            'category' => 'Service Agreement',
            'item_code' => 'ITM-10',
            'description' => 'New',
            'serial_number' => 'SN-10',
            'sbu_number' => 'SBU-10',
            'region' => 'Luzon',
            'start_date' => '2026-01-01',
            'end_date' => '2027-01-01',
            'reason' => 'Second',
            'status' => 'Pending',
            'request_date' => now(),
            'version' => 3,
            'created_by' => 1,
        ]);
        ContractAmendment::whereKey($a2->amendment_id)->update(['created_at' => now()]);

        $desc = $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->getJson('/api/contract-amendments')
            ->assertOk();
        $this->assertSame(['New Amendment Co', 'Old Amendment Co'], array_column($desc->json('data'), 'businessPartner'));
        $this->assertNotEmpty($desc->json('data.0.createdAt'));
        $this->assertSame((int) $a2->amendment_id, $desc->json('data.0.amendmentDbId'));

        $asc = $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->getJson('/api/contract-amendments?sort_dir=asc')
            ->assertOk();
        $this->assertSame(['Old Amendment Co', 'New Amendment Co'], array_column($asc->json('data'), 'businessPartner'));
    }
}
