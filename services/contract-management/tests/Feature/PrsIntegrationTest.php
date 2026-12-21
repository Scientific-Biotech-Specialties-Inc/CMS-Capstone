<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\ContractApprovalStatus;
use App\Models\ContractCategory;
use App\Models\ContractRegion;
use App\Models\ContractStatus;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class PrsIntegrationTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_codes_can_be_assigned_or_generated(): void
    {
        $path = '/api/integrations/v1/products';
        $details = [
            'product_name' => 'Router',
            'sbu_number' => 'SBU-001',
            'description' => 'Network router',
            'category' => 'Networking',
        ];

        $this->withoutMiddleware();
        $this->postJson($path, [...$details, 'item_code' => 'ITM-0001'])
            ->assertCreated()->assertJsonPath('data.item_code', 'ITM-0001');
        $this->postJson($path, $details)->assertCreated()->assertJsonPath('data.item_code', 'ITM-0002');
        $this->postJson($path, [...$details, 'item_code' => 'ITM-0001'])->assertUnprocessable();
    }

    public function test_catalog_accepts_a_private_peer_without_a_user_token(): void
    {
        config(['services.prs.catalog_networks' => '10.80.1.7/32']);
        Product::create([
            'item_code' => 'ITM-0041',
            'product_name' => 'Router',
            'sbu_number' => 'SBU-001',
            'description' => 'Network router',
            'category' => 'Networking',
            'manufacturer' => 'Example',
            'model' => 'R1',
        ]);

        $path = '/api/integrations/v1/products';
        $this->getJson($path, ['X-Forwarded-For' => '10.80.1.7'])->assertForbidden();
        $this->withServerVariables(['REMOTE_ADDR' => '10.80.1.7'])->getJson($path)
            ->assertOk()
            ->assertJsonPath('data.0.item_code', 'ITM-0041')
            ->assertJsonPath('data.0.manufacturer', 'Example')
            ->assertJsonPath('data.0.model', 'R1')
            ->assertJsonMissingPath('data.0.created_at');
    }

    public function test_public_catalog_access_requires_an_explicit_opt_in(): void
    {
        $path = '/api/integrations/v1/products';
        config(['services.prs.catalog_public_read' => false, 'services.prs.catalog_networks' => '']);
        $this->getJson($path)->assertForbidden();

        config(['services.prs.catalog_public_read' => true]);
        $this->getJson($path)->assertOk()->assertJsonPath('data', []);
        $this->postJson('/api/integrations/v1/prs/closing-outcomes', [])->assertUnauthorized();
    }

    public function test_closing_events_are_authenticated_and_replay_safe(): void
    {
        config(['services.prs.inbound_key' => 'test-prs-key']);
        $path = '/api/integrations/v1/prs/closing-outcomes';
        $event = ['event_id' => (string) Str::uuid(), 'prs_activity_id' => 42, 'revision' => 2, 'outcome' => 'Won'];

        $this->postJson($path, $event)->assertUnauthorized();
        $this->withToken('test-prs-key')->postJson($path, $event)->assertCreated();
        $this->postJson($path, $event)->assertOk();
        $this->postJson($path, [...$event, 'outcome' => 'Loss'])->assertConflict();
        $this->postJson($path, [...$event, 'event_id' => (string) Str::uuid(), 'revision' => 1, 'outcome' => 'Follow-up'])
            ->assertCreated();

        $this->assertDatabaseCount('prs_closing_events', 2);
        $this->assertSame('Won', DB::table('prs_closing_events')->where('prs_activity_id', 42)->orderByDesc('revision')->value('outcome'));
    }

    public function test_prs_products_sync_maps_sbu_tinyint_and_generates_item_code_when_blank(): void
    {
        config(['services.prs.inbound_key' => 'test-prs-key']);

        $this->withToken('test-prs-key')
            ->postJson('/api/integrations/v1/prs/products/sync', [
                'products' => [
                    [
                        'id'            => 501,
                        'product_name'  => 'Sysmex XN-1000',
                        'product_code'  => 'PRD-501',
                        'serial_number' => 'SN-PRS-501',
                        'sbu'           => 2,
                        'category'      => 'Hematology',
                        'manufacturer'  => 'Sysmex',
                        'brand'         => 'Sysmex',
                        'model'         => 'XN-1000',
                        'is_active'     => true,
                        'description'   => 'Automated analyzer',
                    ],
                    [
                        'id'            => 502,
                        'product_name'  => 'Mindray BC-5000',
                        'serial_number' => 'SN-PRS-502',
                        'sbu'           => 3,
                        'brand'         => 'Mindray',
                        'model'         => 'BC-5000',
                    ],
                ],
            ])
            ->assertOk()
            ->assertJsonPath('count', 2)
            ->assertJsonPath('data.0.sbu', 2)
            ->assertJsonPath('data.0.sbu_number', 'SBU-002')
            ->assertJsonPath('data.1.item_code', 'ITM-0001')
            ->assertJsonPath('data.1.sbu', 3);

        $this->withHeaders(['X-Integration-Secret' => 'test-prs-key'])
            ->getJson('/api/integrations/v1/prs/products?sbu=2')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.product_code', 'PRD-501')
            ->assertJsonPath('data.0.serial_number', 'SN-PRS-501');
    }

    public function test_prs_closing_status_sync_updates_linked_contract_and_prevents_duplicates(): void
    {
        config(['services.prs.inbound_key' => 'test-prs-key']);
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\SyncContractToMeilisearch::class]);
        Http::fake(['*' => Http::response(['ok' => true], 200)]);

        $category = ContractCategory::firstOrCreate(['category_name' => 'Equipment Lease']);
        $pending = ContractApprovalStatus::firstOrCreate(['status_name' => 'Pending']);
        ContractApprovalStatus::firstOrCreate(['status_name' => 'Approved']);
        ContractApprovalStatus::firstOrCreate(['status_name' => 'Rejected']);
        ContractStatus::firstOrCreate(['status_name' => 'SBSI Review']);
        $region = ContractRegion::firstOrCreate(['region_name' => 'Luzon']);

        $contract = Contract::create([
            'category_id'        => $category->category_id,
            'approval_status_id' => $pending->approval_status_id,
            'region_id'          => $region->region_id,
            'prs_activity_id'    => 9001,
            'bp_name'            => 'St. Luke Medical Center',
            'item_code'          => 'ITM-9001',
            'description'        => 'Analyzer lease',
            'serial_number'      => 'SN-2026-9001',
            'sbu_number'         => 'SBU-001',
            'start_date'         => now()->toDateString(),
            'end_date'           => now()->addYear()->toDateString(),
            'created_by'         => 1,
        ]);

        $eventId = (string) Str::uuid();
        $payload = [
            'event_id'        => $eventId,
            'prs_activity_id' => 9001,
            'revision'        => 1,
            'prs_status'      => 'Won',
        ];

        $this->withToken('test-prs-key')
            ->postJson('/api/integrations/v1/prs/contract-status', $payload)
            ->assertCreated()
            ->assertJsonPath('data.mapped_approval_status', 'Approved')
            ->assertJsonPath('data.mapped_workflow_status', 'SBSI Review')
            ->assertJsonPath('data.contract_id', $contract->contract_id);

        // Exact replay returns 200 and does not duplicate
        $this->withToken('test-prs-key')
            ->postJson('/api/integrations/v1/prs/contract-status', $payload)
            ->assertOk()
            ->assertJsonPath('data.duplicate', true);

        $contract->refresh()->load(['approvalStatus', 'workflowStatus']);
        $this->assertSame('Approved', $contract->approvalStatus?->status_name);
        $this->assertSame('SBSI Review', $contract->workflowStatus?->status_name);
    }

    public function test_prs_closing_handoff_creates_draft_contract_with_existing_category_and_can_submit(): void
    {
        config(['services.prs.inbound_key' => 'test-prs-key']);
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\SyncContractToMeilisearch::class]);
        Http::fake([
            '*/internal/verify-token' => Http::response([
                'valid' => true,
                'user'  => [
                    'id'          => 1,
                    'role'        => 'Sales',
                    'permissions' => ['cms.contracts.create', 'cms.contracts.edit', 'cms.contracts.view'],
                ],
            ], 200),
            '*' => Http::response(['ok' => true], 200),
        ]);

        ContractRegion::firstOrCreate(['region_name' => 'Luzon']);
        ContractCategory::firstOrCreate(['category_name' => 'Equipment Lease']);

        $res = $this->withToken('test-prs-key')
            ->postJson('/api/integrations/v1/prs/closing-outcomes', [
                'event_id'        => (string) Str::uuid(),
                'prs_activity_id' => 9055,
                'revision'        => 1,
                'prs_status'      => 'Closing Completed',
                'category'        => 'Nonexistent PRS Custom Type',
                'institution'     => [
                    'institution_name'   => 'Makati Medical Center',
                    'prs_institution_id' => 12,
                ],
                'product'         => [
                    'product_name'  => 'Roche Cobas c311',
                    'product_code'  => 'PRD-311',
                    'serial_number' => 'SN-311-01',
                    'sbu'           => 4,
                    'brand'         => 'Roche',
                    'model'         => 'c311',
                ],
            ]);

        $res->assertCreated()
            ->assertJsonPath('data.created_contract', true)
            ->assertJsonPath('data.mapped_approval_status', 'Draft');

        $this->assertDatabaseHas('contracts', [
            'prs_activity_id' => 9055,
            'source_system'   => 'PRS',
            'item_code'       => 'PRD-311',
            'sbu_number'      => 'SBU-004',
        ]);
        $this->assertDatabaseMissing('contract_categories', [
            'category_name' => 'Nonexistent PRS Custom Type',
        ]);

        $contractId = $res->json('data.contract_id');
        $this->withToken('test-user-jwt')
            ->postJson("/api/contracts/{$contractId}/submit-draft")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['document_ids']);

        $doc = \App\Models\Document::create([
            'contract_id' => null,
            'uploaded_by' => 1,
            'file_name'   => 'generated-draft.pdf',
            'file_path'   => 'contracts/documents/generated-draft.pdf',
            'file_type'   => 'pdf',
            'file_size'   => 1024,
        ]);

        $this->withToken('test-user-jwt')
            ->postJson("/api/contracts/{$contractId}/draft-document", [
                'document_id' => (string) $doc->getKey(),
            ])
            ->assertOk()
            ->assertJsonPath('data.approval_status', 'Draft')
            ->assertJsonPath('data.documents.0.document_id', (string) $doc->getKey());

        $this->withToken('test-user-jwt')
            ->postJson("/api/contracts/{$contractId}/submit-draft")
            ->assertOk()
            ->assertJsonPath('data.approval_status', 'Pending')
            ->assertJsonPath('data.creator_name', 'PRS Employee');
    }

    public function test_prs_sync_and_webhook_degrade_gracefully_when_tunnel_expired(): void
    {
        config([
            'services.prs.products_url' => 'https://expired-tunnel.trycloudflare.com/api/integrations/cms/products',
            'services.prs.webhook_url'  => 'https://expired-tunnel.trycloudflare.com/api/integrations/cms/contract-outcome',
            'services.prs.outbound_key' => 'test-prs-key',
        ]);

        Product::create([
            'prs_product_id' => 777,
            'item_code'      => 'ITM-0777',
            'serial_number'  => 'SN-2026-0777',
            'product_name'   => 'Existing Local Product',
            'sbu_number'     => 'SBU-001',
            'sbu'            => 1,
            'category'       => 'Equipment',
            'description'    => 'Retained when PRS offline',
            'is_active'      => true,
        ]);

        Http::fake([
            'https://expired-tunnel.trycloudflare.com/*' => Http::response('error code: 1033', 530),
        ]);

        $this->artisan('prs:sync-products')->assertExitCode(0);
        $this->assertDatabaseHas('products', ['item_code' => 'ITM-0777', 'is_active' => true]);

        // Job should log warning and return without throwing when tunnel returns 530 or connection failure.
        (new \App\Jobs\NotifyPrsOfContractUpdateJob(99, 1, 'Approved', 'Won'))->handle();
        Http::assertSentCount(2);
    }

    public function test_prefixed_prs_base_url_does_not_duplicate_api_segment(): void
    {
        config([
            'services.prs.base_url' => 'https://sbsi.tech/api/prs',
            'services.prs.products_url' => '',
            'services.prs.webhook_url' => '',
            'services.prs.outbound_key' => 'test-prs-key',
        ]);

        Http::fake([
            'https://sbsi.tech/api/prs/integrations/cms/products*' => Http::response([
                'data' => [
                    [
                        'product_code' => 'ITM-0888',
                        'product_name' => 'Gateway Product',
                        'sbu' => 1,
                        'is_active' => true,
                    ],
                ],
            ], 200),
            'https://sbsi.tech/api/prs/integrations/cms/contract-outcome' => Http::response(['ok' => true], 200),
        ]);

        $this->artisan('prs:sync-products')->assertExitCode(0);
        $this->assertDatabaseHas('products', ['item_code' => 'ITM-0888', 'product_name' => 'Gateway Product']);

        (new \App\Jobs\NotifyPrsOfContractUpdateJob(101, 2, 'Approved', 'Won'))->handle();

        Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://sbsi.tech/api/prs/integrations/cms/products?')
            && !$request->hasHeader('ngrok-skip-browser-warning'));
        Http::assertSent(fn ($request) => $request->url() === 'https://sbsi.tech/api/prs/integrations/cms/contract-outcome'
            && !$request->hasHeader('ngrok-skip-browser-warning'));
    }

    public function test_ui_catalog_auto_pulls_from_prs_when_empty(): void
    {
        \Illuminate\Support\Facades\Cache::forget('prs_products_auto_pull');
        config([
            'services.prs.base_url' => 'https://sbsi.tech/api/prs',
            'services.prs.products_url' => '',
            'services.prs.outbound_key' => 'test-prs-key',
        ]);

        Http::fake([
            '*/internal/verify-token' => Http::response([
                'valid' => true,
                'user'  => [
                    'id'          => 1,
                    'role'        => 'Sales',
                    'permissions' => ['cms.contracts.view', 'cms.contracts.create'],
                ],
            ], 200),
            'https://sbsi.tech/api/prs/integrations/cms/products*' => Http::response([
                'data' => [
                    [
                        'id'           => 99,
                        'product_code' => 'ITM-0999',
                        'product_name' => 'Auto Synced Analyzer',
                        'sbu'          => 2,
                        'is_active'    => true,
                    ],
                ],
            ], 200),
        ]);

        $this->withToken('test-user-jwt')
            ->getJson('/api/products')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.item_code', 'ITM-0999')
            ->assertJsonPath('data.0.product_name', 'Auto Synced Analyzer');
    }

    public function test_prs_closing_handoff_supports_multiple_products_and_branch_metadata(): void
    {
        config(['services.prs.inbound_key' => 'test-prs-key']);
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\SyncContractToMeilisearch::class]);
        Http::fake([
            '*/internal/verify-token' => Http::response([
                'valid' => true,
                'user'  => [
                    'id'          => 1,
                    'role'        => 'Sales',
                    'permissions' => ['cms.contracts.create', 'cms.contracts.edit', 'cms.contracts.view'],
                ],
            ], 200),
            '*' => Http::response(['ok' => true], 200),
        ]);

        ContractRegion::firstOrCreate(['region_name' => 'Luzon']);
        ContractCategory::firstOrCreate(['category_name' => 'Equipment Lease']);

        $res = $this->withToken('test-prs-key')
            ->postJson('/api/integrations/v1/prs/closing-outcomes', [
                'event_id'           => (string) Str::uuid(),
                'prs_activity_id'    => 9099,
                'revision'           => 1,
                'prs_status'         => 'Approved',
                'institution_name'   => "St. Luke's Medical Center",
                'branch_name'        => 'Global City (BGC)',
                'prs_institution_id' => 1,
                'prs_branch_id'      => 2,
                'products'           => [
                    [
                        'product_name'  => 'Roche Cobas c311',
                        'product_code'  => 'PRD-311',
                        'serial_number' => 'SN-MULTI-311',
                        'sbu'           => 1,
                        'brand'         => 'Roche',
                        'model'         => 'c311',
                    ],
                    [
                        'product_name'  => 'Mindray BS-600',
                        'product_code'  => 'PRD-600',
                        'serial_number' => 'SN-MULTI-600',
                        'sbu'           => 2,
                        'brand'         => 'Mindray',
                        'model'         => 'BS-600',
                    ],
                ],
            ]);

        $res->assertCreated()
            ->assertJsonPath('data.created_contract', true)
            ->assertJsonPath('data.mapped_approval_status', 'Draft')
            ->assertJsonPath('data.products_count', 2)
            ->assertJsonPath('data.equipment_items.0.equipment_name', 'Roche Cobas c311')
            ->assertJsonPath('data.equipment_items.1.equipment_name', 'Mindray BS-600');

        $contractId = $res->json('data.contract_id');
        $this->assertDatabaseHas('contracts', [
            'contract_id' => $contractId,
            'sbsi_branch' => 'Global City (BGC)',
            'item_code'   => 'PRD-311',
        ]);
        $this->assertDatabaseHas('products', ['item_code' => 'PRD-311', 'product_name' => 'Roche Cobas c311']);
        $this->assertDatabaseHas('products', ['item_code' => 'PRD-600', 'product_name' => 'Mindray BS-600']);

        $contract = \App\Models\Contract::findOrFail($contractId);
        $this->assertSame("St. Luke's Medical Center", $contract->bp_name);
        $this->assertCount(2, $contract->equipment_items);
        $this->assertCount(2, $contract->product_snapshot['products']);
    }

    public function test_prs_and_serms_drafts_can_only_be_submitted_by_employee_or_officer(): void
    {
        \Illuminate\Support\Facades\Bus::fake([\App\Jobs\SyncContractToMeilisearch::class]);
        $draftStatus = ContractApprovalStatus::firstOrCreate(['status_name' => 'Draft']);
        $region = ContractRegion::firstOrCreate(['region_name' => 'Luzon']);
        $category = ContractCategory::firstOrCreate(['category_name' => 'Equipment Lease']);

        $contract = Contract::create([
            'contract_code'      => 'CTR-DRAFT-ROLE-1',
            'bp_name'            => 'St. Luke\'s Medical Center',
            'category_id'        => $category->category_id,
            'item_code'          => 'ITM-0901',
            'description'        => 'PRS Closing Draft',
            'serial_number'      => 'SN-0901',
            'region_id'          => $region->region_id,
            'approval_status_id' => $draftStatus->approval_status_id,
            'source_system'      => 'PRS',
            'start_date'         => now()->toDateString(),
            'end_date'           => now()->addYear()->toDateString(),
        ]);

        $doc = \App\Models\Document::create([
            'contract_id' => $contract->contract_id,
            'uploaded_by' => 1,
            'file_name'   => 'draft.pdf',
            'file_path'   => 'contracts/documents/draft.pdf',
            'file_type'   => 'pdf',
            'file_size'   => 1024,
        ]);

        Http::fake([
            '*/internal/verify-token' => function (\Illuminate\Http\Client\Request $request) {
                $token = (string) ($request['token'] ?? '');
                $roleMap = [
                    'mgr-jwt'   => ['id' => 10, 'role' => 'Manager'],
                    'adm-jwt'   => ['id' => 11, 'role' => 'Admin'],
                    'sales-jwt' => ['id' => 12, 'role' => 'Sales'],
                ];
                $u = $roleMap[$token] ?? ['id' => 12, 'role' => 'Sales'];

                return Http::response([
                    'valid' => true,
                    'user'  => ['id' => $u['id'], 'role' => $u['role'], 'permissions' => ['cms.contracts.edit', 'cms.contracts.create']],
                ], 200);
            },
            '*' => Http::response(['ok' => true], 200),
        ]);

        $updatePayload = [
            'bp_name'       => 'St. Luke\'s Medical Center',
            'category'      => 'Equipment Lease',
            'item_code'     => 'ITM-0901',
            'description'   => 'Updated by Sales',
            'serial_number' => 'SN-0901',
            'sbu_number'    => 'SBU-001',
            'region'        => 'Luzon',
            'start_date'    => now()->toDateString(),
            'end_date'      => now()->addYear()->toDateString(),
            'document_ids'  => [(string) $doc->getKey()],
        ];

        foreach (['mgr-jwt', 'adm-jwt'] as $token) {
            $this->withToken($token)
                ->putJson("/api/contracts/{$contract->contract_id}", $updatePayload)
                ->assertStatus(403);

            $this->withToken($token)
                ->postJson("/api/contracts/{$contract->contract_id}/draft-document", ['document_id' => (string) $doc->getKey()])
                ->assertStatus(403);

            $this->withToken($token)
                ->postJson("/api/contracts/{$contract->contract_id}/submit-draft")
                ->assertStatus(403);
        }

        $this->withToken('sales-jwt')
            ->putJson("/api/contracts/{$contract->contract_id}", $updatePayload)
            ->assertOk();

        $this->withToken('sales-jwt')
            ->postJson("/api/contracts/{$contract->contract_id}/draft-document", ['document_id' => (string) $doc->getKey()])
            ->assertOk();

        $this->withToken('sales-jwt')
            ->postJson("/api/contracts/{$contract->contract_id}/submit-draft")
            ->assertOk()
            ->assertJsonPath('data.approval_status', 'Pending');
    }

    public function test_contract_requests_excludes_draft_and_approved_and_orders_pending_before_rejected(): void
    {
        $draftStatus = ContractApprovalStatus::firstOrCreate(['status_name' => 'Draft']);
        $pendingStatus = ContractApprovalStatus::firstOrCreate(['status_name' => 'Pending']);
        $approvedStatus = ContractApprovalStatus::firstOrCreate(['status_name' => 'Approved']);
        $rejectedStatus = ContractApprovalStatus::firstOrCreate(['status_name' => 'Rejected']);
        $region = ContractRegion::firstOrCreate(['region_name' => 'Luzon']);
        $category = ContractCategory::firstOrCreate(['category_name' => 'Equipment Lease']);

        $base = [
            'category_id' => $category->category_id,
            'description' => 'Request ordering test',
            'region_id'   => $region->region_id,
            'start_date'  => now()->toDateString(),
            'end_date'    => now()->addYear()->toDateString(),
        ];

        Contract::create($base + ['contract_code' => 'CTR-REQ-1', 'bp_name' => 'Draft Partner', 'item_code' => 'ITM-1', 'serial_number' => 'SN-1', 'approval_status_id' => $draftStatus->approval_status_id]);
        Contract::create($base + ['contract_code' => 'CTR-REQ-2', 'bp_name' => 'Rejected Partner', 'item_code' => 'ITM-2', 'serial_number' => 'SN-2', 'approval_status_id' => $rejectedStatus->approval_status_id]);
        Contract::create($base + ['contract_code' => 'CTR-REQ-3', 'bp_name' => 'Approved Partner', 'item_code' => 'ITM-3', 'serial_number' => 'SN-3', 'approval_status_id' => $approvedStatus->approval_status_id]);
        Contract::create($base + ['contract_code' => 'CTR-REQ-4', 'bp_name' => 'Pending Partner', 'item_code' => 'ITM-4', 'serial_number' => 'SN-4', 'approval_status_id' => $pendingStatus->approval_status_id]);

        Http::fake([
            '*/internal/verify-token' => Http::response([
                'valid' => true,
                'user'  => ['id' => 99, 'role' => 'Manager', 'permissions' => ['cms.contracts.approve', 'cms.contracts.view']],
            ], 200),
            '*' => Http::response(['data' => []], 200),
        ]);

        $res = $this->withToken('mgr-jwt')
            ->getJson('/api/contract-requests')
            ->assertOk()
            ->assertJsonCount(2, 'data');

        $this->assertSame('Pending', $res->json('data.0.approval_status'));
        $this->assertSame('Pending Partner', $res->json('data.0.bp_name'));
        $this->assertSame('Rejected', $res->json('data.1.approval_status'));
        $this->assertSame('Rejected Partner', $res->json('data.1.bp_name'));
    }

    public function test_equipment_items_persist_per_row_codes_and_enforce_prs_non_empty_fields(): void
    {
        \Illuminate\Support\Facades\Queue::fake([\App\Jobs\SyncContractToMeilisearch::class]);

        ContractApprovalStatus::firstOrCreate(['status_name' => 'Draft']);
        ContractApprovalStatus::firstOrCreate(['status_name' => 'Pending']);
        ContractRegion::firstOrCreate(['region_name' => 'Luzon']);
        ContractCategory::firstOrCreate(['category_name' => 'Equipment Lease']);

        $prsProduct = Product::create([
            'prs_product_id' => 910,
            'item_code'      => 'ITM-0910',
            'serial_number'  => null, // empty in PRS -> remains editable
            'product_name'   => 'Synced Analyzer',
            'brand'          => 'Oxoid',
            'model'          => 'OX-910',
            'sbu_number'     => 'SBU-004',
            'sbu'            => 4,
            'category'       => 'Equipment',
            'description'    => 'Authoritative PRS Description',
            'is_active'      => true,
        ]);

        $doc = \App\Models\Document::create([
            'file_name'   => 'draft.pdf',
            'file_type'   => 'pdf',
            'file_path'   => 'contracts/draft.pdf',
            'file_size'   => 1234,
            'uploaded_by' => 7,
        ]);

        Http::fake([
            '*/internal/verify-token' => Http::response([
                'valid' => true,
                'user'  => ['id' => 7, 'role' => 'Admin', 'permissions' => ['cms.contracts.create', 'cms.contracts.view'], 'department' => 'Sales & Marketing'],
            ], 200),
            '*' => Http::response(['data' => []], 200),
        ]);

        $res = $this->withToken('admin-jwt')
            ->postJson('/api/contracts', [
                'bp_name'           => 'St. Luke Medical',
                'category'          => 'Equipment Lease',
                'region'            => 'Luzon',
                'sbsi_branch'       => 'Main Office',
                'start_date'        => now()->toDateString(),
                'end_date'          => now()->addYear()->toDateString(),
                'product_id'        => $prsProduct->id,
                'draft_document_id' => (string) $doc->getKey(),
                'document_ids'      => [(string) $doc->getKey()],
                'equipment_items'   => [
                    [
                        'product_id'     => $prsProduct->id,
                        'item_code'      => 'ITM-9999', // attempted tamper
                        'description'    => 'Tampered desc',
                        'serial_number'  => 'SN-2026-0910', // user fills blank PRS field
                        'sbu_number'     => 'SBU-999', // attempted tamper
                        'equipment_name' => 'Tampered Name',
                        'brand'          => 'Tampered Brand',
                        'model'          => 'Tampered Model',
                        'from_prs'       => true,
                    ],
                    [
                        'item_code'      => 'ITM-0202',
                        'description'    => 'Manual second item',
                        'serial_number'  => 'SN-2026-0202',
                        'sbu_number'     => 'SBU-002',
                        'equipment_name' => 'Secondary Unit',
                        'brand'          => 'Sysmex',
                        'model'          => 'XN-1000',
                        'from_prs'       => false,
                    ],
                ],
            ])
            ->assertCreated();

        $items = $res->json('data.equipment_items');
        $this->assertCount(2, $items);

        // Row 0 keeps authoritative non-empty PRS values and accepts user serial_number
        $this->assertSame('ITM-0910', $items[0]['item_code']);
        $this->assertSame('Authoritative PRS Description', $items[0]['description']);
        $this->assertSame('SBU-004', $items[0]['sbu_number']);
        $this->assertSame('Synced Analyzer', $items[0]['equipment_name']);
        $this->assertSame('Oxoid', $items[0]['brand']);
        $this->assertSame('OX-910', $items[0]['model']);
        $this->assertSame('SN-2026-0910', $items[0]['serial_number']);
        $this->assertTrue($items[0]['from_prs']);
        $this->assertNotContains('serial_number', $items[0]['locked_fields']);
        $this->assertContains('item_code', $items[0]['locked_fields']);

        // Row 1 persists its own distinct item code, description, serial number, and SBU
        $this->assertSame('ITM-0202', $items[1]['item_code']);
        $this->assertSame('Manual second item', $items[1]['description']);
        $this->assertSame('SN-2026-0202', $items[1]['serial_number']);
        $this->assertSame('SBU-002', $items[1]['sbu_number']);
        $this->assertFalse($items[1]['from_prs']);
    }
}
