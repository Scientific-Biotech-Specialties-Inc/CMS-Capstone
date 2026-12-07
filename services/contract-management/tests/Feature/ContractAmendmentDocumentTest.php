<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\ContractAmendment;
use App\Models\ContractApprovalStatus;
use App\Models\ContractCategory;
use App\Models\ContractRegion;
use App\Models\ContractStatus;
use App\Models\Document;
use App\Services\MalwareScanResult;
use App\Services\MalwareScannerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Tests\TestCase;

class ContractAmendmentDocumentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([
            \App\Jobs\SyncContractToMeilisearch::class,
            \App\Jobs\RemoveContractFromMeilisearch::class,
        ]);
        Storage::fake(config('filesystems.default', 'local'));
        $this->mock(MalwareScannerService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('scan')->andReturn(MalwareScanResult::clean());
            $mock->shouldReceive('isAvailable')->andReturn(false);
        });
    }

    private function mockAuth(string $role = 'Manager', int $userId = 10, array $permissions = []): void
    {
        Http::fake([
            'http://auth-service:8000/api/internal/verify-token' => Http::response([
                'valid' => true,
                'user' => [
                    'id' => $userId,
                    'email' => strtolower($role) . '@sbsi.com',
                    'first_name' => $role,
                    'last_name' => 'Tester',
                    'role' => $role,
                    'permissions' => $permissions,
                    'department' => 'Sales & Marketing',
                ],
            ], 200),
            'http://auth-service:8000/api/internal/users/batch' => Http::response([
                'data' => [
                    ['id' => $userId, 'first_name' => $role, 'last_name' => 'Tester'],
                ],
            ], 200),
        ]);
    }

    private function createApprovedContract(array $overrides = []): Contract
    {
        $category = ContractCategory::firstOrCreate(['category_name' => 'Service Agreement']);
        $region = ContractRegion::firstOrCreate(['region_name' => 'Luzon']);
        $approvalStatus = ContractApprovalStatus::firstOrCreate(['status_name' => 'Approved']);
        $status = ContractStatus::firstOrCreate(['status_name' => 'SBSI Review']);

        return Contract::create(array_merge([
            'contract_code' => 'CTR-AMD001',
            'category_id' => $category->category_id,
            'bp_name' => 'Acme Corp',
            'item_code' => 'ITM-0041',
            'description' => 'Managed Support',
            'serial_number' => 'SN-2026-0041',
            'sbu_number' => 'SBU-001',
            'region_id' => $region->region_id,
            'approval_status_id' => $approvalStatus->approval_status_id,
            'workflow_status_id' => $status->status_id,
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'created_by' => 42,
            'execution_required' => true,
        ], $overrides));
    }

    public function test_upload_stores_editor_html_and_editor_source_endpoint_returns_it(): void
    {
        Queue::fake();
        $this->mockAuth('Sales', 42, ['cms.contracts.create', 'cms.contracts.view']);

        $file = UploadedFile::fake()->createWithContent('draft.pdf', "%PDF-1.4\n%EOF");
        $html = '<h1>Contract Agreement</h1><p>Revised terms.</p>';

        $upload = $this->withHeaders([
            'Authorization' => 'Bearer valid-token',
            'Accept' => 'application/json',
        ])->post('/api/documents/upload', [
            'file' => $file,
            'editor_html' => $html,
        ]);

        $upload->assertCreated()
            ->assertJsonPath('data.has_editor_html', true);

        $docId = $upload->json('data.document_id');

        $source = $this->withHeaders([
            'Authorization' => 'Bearer valid-token',
            'Accept' => 'application/json',
        ])->getJson("/api/documents/{$docId}/editor-source");

        $source->assertOk()
            ->assertJsonPath('data.editor_html', $html);
    }

    public function test_upload_rejects_replacing_a_signed_document(): void
    {
        Queue::fake();
        $this->mockAuth('Sales', 42, ['cms.contracts.create']);

        $signedDoc = Document::create([
            'uuid' => 'signed-uuid-1',
            'file_name' => 'signed-contract.pdf',
            'file_path' => 'contracts/documents/signed.pdf',
            'document_url' => '/storage/signed.pdf',
            'file_type' => 'pdf',
            'file_size' => 1024,
            'uploaded_by' => 42,
            'uploaded_at' => now(),
            'scan_status' => 'clean',
            'doc_category' => 'signed',
        ]);

        $file = UploadedFile::fake()->createWithContent('attempt.pdf', "%PDF-1.4\n%EOF");

        $res = $this->withHeaders([
            'Authorization' => 'Bearer valid-token',
            'Accept' => 'application/json',
        ])->post('/api/documents/upload', [
            'file' => $file,
            'replaces_document_id' => (string) $signedDoc->getKey(),
        ]);

        $res->assertStatus(422)
            ->assertJsonValidationErrors(['replaces_document_id']);
    }

    public function test_approved_amendment_never_unlinks_existing_documents_and_promotes_unsigned_replacement_draft(): void
    {
        $this->mockAuth('Manager', 10, ['cms.contracts.create', 'cms.contracts.view', 'cms.contracts.approve']);

        $contract = $this->createApprovedContract();

        $oldDraft = Document::create([
            'contract_id' => $contract->contract_id,
            'uuid' => 'old-draft-uuid',
            'file_name' => 'original-draft.pdf',
            'file_path' => 'contracts/documents/original-draft.pdf',
            'document_url' => '/storage/original-draft.pdf',
            'file_type' => 'pdf',
            'file_size' => 1024,
            'uploaded_by' => 42,
            'uploaded_at' => now(),
            'scan_status' => 'clean',
            'doc_category' => 'draft',
        ]);

        $supportingDoc = Document::create([
            'contract_id' => $contract->contract_id,
            'uuid' => 'supporting-uuid',
            'file_name' => 'annex-a.pdf',
            'file_path' => 'contracts/documents/annex-a.pdf',
            'document_url' => '/storage/annex-a.pdf',
            'file_type' => 'pdf',
            'file_size' => 512,
            'uploaded_by' => 42,
            'uploaded_at' => now(),
            'scan_status' => 'clean',
        ]);

        $contract->update(['execution_draft_id' => (string) $oldDraft->getKey()]);

        $revisedDraft = Document::create([
            'contract_id' => null,
            'uuid' => 'revised-draft-uuid',
            'file_name' => 'revised-draft.pdf',
            'file_path' => 'contracts/documents/revised-draft.pdf',
            'document_url' => '/storage/revised-draft.pdf',
            'file_type' => 'pdf',
            'file_size' => 2048,
            'uploaded_by' => 10,
            'uploaded_at' => now(),
            'scan_status' => 'clean',
            'replaces_document_id' => (string) $oldDraft->getKey(),
            'editor_html' => '<p>Updated draft</p>',
        ]);

        // Submit amendment with ONLY the new revised draft (omitting oldDraft & supportingDoc)
        $res = $this->withHeaders([
            'Authorization' => 'Bearer valid-token',
            'Accept' => 'application/json',
        ])->postJson('/api/contract-amendments', [
            'contractId' => $contract->contract_id,
            'businessPartner' => 'Acme Corp',
            'category' => 'Service Agreement',
            'itemCode' => 'ITM-0041',
            'description' => 'Managed Support Extended',
            'serialNo' => 'SN-2026-0041',
            'sbuNumber' => 'SBU-001',
            'region' => 'Luzon',
            'startDate' => '2026-01-01',
            'endDate' => '2027-12-31',
            'reason' => 'Extending term and updating unsigned draft.',
            'docs' => [
                ['id' => (string) $revisedDraft->getKey()],
            ],
        ]);

        $res->assertCreated();

        // Both pre-existing docs MUST still be linked to the contract (append-only)
        $this->assertSame($contract->contract_id, $oldDraft->fresh()->contract_id);
        $this->assertSame($contract->contract_id, $supportingDoc->fresh()->contract_id);

        // Revised draft MUST be linked, marked as draft, and promoted to execution_draft_id
        $this->assertSame($contract->contract_id, $revisedDraft->fresh()->contract_id);
        $this->assertSame('draft', $revisedDraft->fresh()->doc_category);
        $this->assertSame((string) $revisedDraft->getKey(), $contract->fresh()->execution_draft_id);
    }

    public function test_amendment_creation_is_rejected_with_422_when_contract_is_signed(): void
    {
        $this->mockAuth('Sales', 42, ['cms.contracts.create', 'cms.contracts.view']);

        $signedStatus = ContractStatus::firstOrCreate(['status_name' => 'Signed']);
        $contract = $this->createApprovedContract([
            'workflow_status_id' => $signedStatus->status_id,
            'signed_document_id' => 'signed-doc-001',
        ]);

        $res = $this->withHeaders([
            'Authorization' => 'Bearer valid-token',
            'Accept' => 'application/json',
        ])->postJson('/api/contract-amendments', [
            'contractId' => $contract->contract_id,
            'businessPartner' => 'Acme Corp Renamed',
            'category' => 'Service Agreement',
            'itemCode' => 'ITM-0041',
            'description' => 'Attempted post-signing edit',
            'serialNo' => 'SN-2026-0041',
            'sbuNumber' => 'SBU-001',
            'region' => 'Luzon',
            'startDate' => '2026-01-01',
            'endDate' => '2026-12-31',
            'reason' => 'Trying to edit signed contract',
        ]);

        $res->assertStatus(422)
            ->assertJsonPath('message', 'Amendments are locked because this contract is already signed.');
    }

    public function test_pending_amendment_approval_is_rejected_with_422_once_contract_becomes_signed(): void
    {
        $signedStatus = ContractStatus::firstOrCreate(['status_name' => 'Signed']);
        $contract = $this->createApprovedContract([
            'workflow_status_id' => $signedStatus->status_id,
            'signed_document_id' => 'signed-doc-002',
        ]);

        // Pre-existing pending amendment submitted before signing
        $amendment = ContractAmendment::create([
            'contract_id' => $contract->contract_id,
            'bp_name' => 'Acme Corp',
            'category' => 'Service Agreement',
            'item_code' => 'ITM-0041',
            'description' => 'Pending edit before signing',
            'serial_number' => 'SN-2026-0041',
            'sbu_number' => 'SBU-001',
            'region' => 'Luzon',
            'start_date' => '2026-01-01',
            'end_date' => '2026-12-31',
            'reason' => 'Submitted before signing',
            'status' => 'Pending',
            'request_date' => now()->toDateString(),
            'version' => 2,
            'created_by' => 42,
        ]);

        $this->mockAuth('Manager', 10, ['cms.contracts.approve', 'cms.contracts.view']);
        $approveRes = $this->withHeaders([
            'Authorization' => 'Bearer valid-token',
            'Accept' => 'application/json',
        ])->patchJson("/api/contract-amendments/AMD-{$amendment->amendment_id}/status", [
            'status' => 'Approved',
        ]);

        $approveRes->assertStatus(422)
            ->assertJsonPath('message', 'Cannot approve an amendment because this contract is already signed and locked.');

        // Manager can still cleanly reject the stale pending amendment
        $rejectRes = $this->withHeaders([
            'Authorization' => 'Bearer valid-token',
            'Accept' => 'application/json',
        ])->patchJson("/api/contract-amendments/AMD-{$amendment->amendment_id}/status", [
            'status' => 'Rejected',
            'rejection_reason' => 'Contract is already signed.',
        ]);

        $rejectRes->assertOk();
    }
}
