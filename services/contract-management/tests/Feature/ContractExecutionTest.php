<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\SyncContractToMeilisearch;
use App\Jobs\NotifyExecutionReviewers;
use App\Models\Contract;
use App\Models\ContractStatus;
use App\Models\Document;
use App\Policies\ContractExecutionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class ContractExecutionTest extends TestCase
{
    use RefreshDatabase;

    private Contract $contract;
    private string $draft;
    private array $ownerPermissions = [];
    private array $managerPermissions = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['clamav.enabled' => false]);
        Storage::fake(config('filesystems.default', 'local'));
        Bus::fake([SyncContractToMeilisearch::class, NotifyExecutionReviewers::class]);
        $this->draft = $this->createDraftPdf();
        $this->contract = Contract::create([
            'created_by' => 42, 'execution_required' => true, 'execution_draft_id' => $this->draft,
            'approval_status_id' => 2, 'workflow_status_id' => ContractStatus::where('status_name', 'SBSI Review')->value('status_id'),
            'end_date' => now()->addYear(),
        ]);
        Document::findOrFail($this->draft)->update(['contract_id' => $this->contract->getKey()]);
        Http::fake([
            '*/internal/verify-token' => function ($request) {
                [$id, $role, $extra] = match ($request['token']) {
                    'owner' => [42, 'Custom Sales', $this->ownerPermissions],
                    'manager' => [43, 'Manager', $this->managerPermissions],
                    'ceo' => [44, 'CEO', []],
                    'admin' => [46, 'Admin', ['cms.contracts.view', 'cms.contracts.delete']],
                    default => [45, 'Employee', []],
                };
                return Http::response(['valid' => true, 'user' => [
                    'id' => $id, 'role' => $role, 'department' => 'Sales & Marketing',
                    'permissions' => [...$extra, 'cms.contracts.view'],
                ]]);
            },
        ]);
    }

    public function test_only_confirmed_signing_enables_lifecycle_and_notarization_is_optional(): void
    {
        $this->assertSame('pending_execution', $this->contract->lifecycle_status);
        $this->stageAction('owner', 'submit', 'Client Review')->assertConflict();
        $this->stageAction('other', 'submit', 'SBSI Review')->assertForbidden();
        $submission = $this->stageAction('owner', 'submit', 'SBSI Review')->assertOk()->json('data.id');
        $this->stageAction('owner', 'confirm', 'SBSI Review', ['submission_id' => $submission])->assertForbidden();
        $this->stageAction('manager', 'confirm', 'SBSI Review', ['submission_id' => $submission])->assertOk();

        $this->ownerPermissions = [ContractExecutionPolicy::BYPASS];
        $this->stageAction('owner', 'submit', 'Client Review')->assertOk()->assertJsonPath('data.state', 'confirmed');
        $this->stageAction('owner', 'submit', 'For Signing', ['method' => 'scanned_upload'])->assertUnprocessable();
        $signed = $this->stageAction('owner', 'submit', 'For Signing', [
            'method' => 'scanned_upload', 'file' => $this->pdf(),
        ])->assertOk()->assertJsonPath('data.state', 'pending')->json('data');
        $this->assertSame('pending_execution', $this->contract->refresh()->lifecycle_status);
        $this->assertNull($this->contract->signed_document_id);

        $this->stageAction('ceo', 'confirm', 'For Signing', ['submission_id' => $signed['id']])->assertOk();
        $this->assertSame($signed['document_id'], $this->contract->refresh()->signed_document_id);
        $this->assertSame('active', $this->contract->lifecycle_status);
        $this->stageAction('owner', 'submit', 'Signed', ['file' => $this->pdf()])->assertOk();
        $this->assertSame('Notarized PDF', $this->contract->refresh()->workflowStatus->status_name);
    }

    public function test_pause_resumes_the_same_stage_and_replacing_the_pdf_restarts_approval_once(): void
    {
        $this->ownerPermissions = [ContractExecutionPolicy::BYPASS];
        $this->stageAction('owner', 'submit', 'SBSI Review')->assertOk();
        $this->stageAction('manager', 'pause', 'Client Review', ['reason' => 'Client requested a revision'])->assertOk();
        $this->stageAction('owner', 'submit', 'Client Review')->assertConflict();
        $this->stageAction('owner', 'resume', 'Client Review', ['reason' => 'Client accepted existing terms'])->assertOk();
        $this->assertSame('Client Review', $this->contract->refresh()->workflowStatus->status_name);

        $this->stageAction('owner', 'pause', 'Client Review', ['reason' => 'New draft needed'])->assertOk();
        $operation = (string) Str::uuid();
        $first = $this->stageAction('owner', 'revise', 'Client Review', ['operation_id' => $operation, 'file' => $this->pdf()])->assertOk();
        $this->stageAction('owner', 'revise', 'Client Review', ['operation_id' => $operation, 'file' => $this->pdf()])
            ->assertOk()->assertJsonPath('data.id', $first->json('data.id'));
        $this->assertNotSame($this->draft, $this->contract->refresh()->execution_draft_id);
        $this->assertSame('Pending', $this->contract->approvalStatus->status_name);
        $this->assertNull($this->contract->workflow_status_id);
        $this->assertNotNull(Document::find($this->draft));
    }

    public function test_in_app_signature_records_the_selected_page_and_position(): void
    {
        $this->contract->update(['workflow_status_id' => ContractStatus::where('status_name', 'For Signing')->value('status_id')]);
        $submission = $this->stageAction('owner', 'submit', 'For Signing', [
            'method' => 'e_signature', 'file' => $this->pdf(), 'signer_name' => 'Contract Owner',
            'signature_page' => 2, 'signature_x' => 0.4, 'signature_y' => 0.65,
        ])->assertOk()->assertJsonPath('data.state', 'pending')->json('data');
        $document = Document::findOrFail($submission['document_id']);
        $this->assertSame('e_signature', $document->signature_method);
        $this->assertSame($this->draft, $document->replaces_document_id);
        $this->assertSame(2, $document->signature_evidence['page']);
        $this->assertSame(0.4, $document->signature_evidence['x']);
        $this->assertSame(0.65, $document->signature_evidence['y']);
    }

    public function test_pending_signed_pdf_notifies_reviewers_using_the_contract_number(): void
    {
        $this->contract->update(['workflow_status_id' => ContractStatus::where('status_name', 'For Signing')->value('status_id')]);
        $eventId = $this->stageAction('owner', 'submit', 'For Signing', [
            'method' => 'scanned_upload', 'file' => $this->pdf(),
        ])->assertOk()->json('data.id');

        Bus::assertDispatched(NotifyExecutionReviewers::class);
        Http::fake([
            '*/internal/users-by-roles*' => Http::response(['data' => [['id' => 43, 'role' => 'Manager']]]),
            '*/internal/push' => Http::response([], 201),
        ]);
        app()->call([(new NotifyExecutionReviewers($eventId)), 'handle']);

        $number = $this->contract->getKey();
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/internal/push')
            && $request['target_user_id'] === 43
            && $request['message'] === "Contract Number #{$number} with a submitted signed PDF is waiting for confirmation from Manager or CEO.");
    }

    public function test_execution_show_auto_heals_approved_contract_and_links_latest_pdf_draft(): void
    {
        $approvedId = \App\Models\ContractApprovalStatus::firstOrCreate(['status_name' => 'Approved'])->approval_status_id;
        $contract = Contract::create([
            'created_by' => 42,
            'execution_required' => false,
            'execution_draft_id' => null,
            'approval_status_id' => $approvedId,
            'workflow_status_id' => null,
            'end_date' => now()->addYear(),
        ]);
        $firstPdfId = $this->createDraftPdf();
        $secondPdfId = $this->createDraftPdf();
        Document::whereIn('_id', [$firstPdfId, $secondPdfId])->update(['contract_id' => $contract->getKey()]);

        $res = $this->withHeaders(['Authorization' => 'Bearer owner', 'Accept' => 'application/json'])
            ->get('/api/contracts/'.$contract->getKey().'/execution')
            ->assertOk();

        $res->assertJsonPath('data.enabled', true)
            ->assertJsonPath('data.stage', 'SBSI Review')
            ->assertJsonPath('data.draft_document_id', $secondPdfId)
            ->assertJsonPath('data.allowed.submit', true);

        $contract->refresh();
        $this->assertTrue((bool) $contract->execution_required);
        $this->assertSame($secondPdfId, $contract->execution_draft_id);
        $this->assertSame('SBSI Review', $contract->workflowStatus?->status_name);
    }

    public function test_pending_scan_draft_is_allowed_when_clamav_is_unavailable_and_blocked_when_running(): void
    {
        Document::findOrFail($this->draft)->update(['scan_status' => 'pending']);

        $this->mock(\App\Services\MalwareScannerService::class, function ($mock): void {
            $mock->shouldReceive('isAvailable')->andReturn(true);
        });

        $this->stageAction('owner', 'submit', 'SBSI Review')
            ->assertStatus(409)
            ->assertJsonPath('message', 'The approved draft PDF is unavailable.');

        $this->mock(\App\Services\MalwareScannerService::class, function ($mock): void {
            $mock->shouldReceive('isAvailable')->andReturn(false);
        });

        $this->stageAction('owner', 'submit', 'SBSI Review')->assertOk();
    }

    public function test_execution_show_hides_confirm_from_submitter_when_enforce_sod_is_enabled(): void
    {
        config(['services.features.enforce_sod' => true]);
        $this->contract->update(['created_by' => 43]);
        $this->stageAction('manager', 'submit', 'SBSI Review')->assertOk();

        $this->withHeaders(['Authorization' => 'Bearer manager', 'Accept' => 'application/json'])
            ->get('/api/contracts/'.$this->contract->getKey().'/execution')
            ->assertOk()
            ->assertJsonPath('data.awaiting_confirmation', true)
            ->assertJsonPath('data.allowed.confirm', false);
    }

    public function test_manager_cannot_submit_or_revise_unowned_contract_even_with_bypass_but_can_confirm(): void
    {
        $this->managerPermissions = [
            ContractExecutionPolicy::BYPASS,
            'cms.contracts.edit',
            'cms.contracts.approve',
        ];

        $this->withHeaders(['Authorization' => 'Bearer manager', 'Accept' => 'application/json'])
            ->get('/api/contracts/'.$this->contract->getKey().'/execution')
            ->assertOk()
            ->assertJsonPath('data.allowed.submit', false)
            ->assertJsonPath('data.allowed.pause', true);

        $this->stageAction('manager', 'submit', 'SBSI Review')->assertForbidden();
        $this->stageAction('owner', 'submit', 'SBSI Review')->assertOk();
        $pendingId = $this->contract->executionEvents()->where('state', 'pending')->value('id');
        $this->stageAction('manager', 'confirm', 'SBSI Review', ['submission_id' => $pendingId])->assertOk();

        $this->stageAction('manager', 'pause', 'Client Review', ['reason' => 'Needs update'])->assertOk();
        $this->stageAction('manager', 'revise', 'Client Review', ['file' => $this->pdf()])->assertForbidden();
    }

    public function test_admin_can_view_execution_history_as_overseer_without_mutation_access(): void
    {
        $submission = $this->stageAction('owner', 'submit', 'SBSI Review')->assertOk()->json('data.id');

        $this->withHeaders(['Authorization' => 'Bearer admin', 'Accept' => 'application/json'])
            ->get('/api/contracts/'.$this->contract->getKey().'/execution')
            ->assertOk()
            ->assertJsonPath('data.pending.id', $submission)
            ->assertJsonCount(1, 'data.history')
            ->assertJsonPath('data.allowed.submit', false)
            ->assertJsonPath('data.allowed.confirm', false)
            ->assertJsonPath('data.allowed.pause', false)
            ->assertJsonPath('data.allowed.resume', false)
            ->assertJsonPath('data.allowed.revise', false);

        $this->stageAction('admin', 'submit', 'SBSI Review')->assertForbidden();
        $this->stageAction('admin', 'confirm', 'SBSI Review', ['submission_id' => $submission])->assertForbidden();
        $this->stageAction('admin', 'pause', 'SBSI Review', ['reason' => 'Admin cannot pause'])->assertForbidden();
    }

    public function test_reviewer_can_inspect_pending_execution_document_before_confirming(): void
    {
        $submission = $this->stageAction('owner', 'submit', 'SBSI Review')->assertOk()->json('data.id');

        $this->withHeaders(['Authorization' => 'Bearer manager', 'Accept' => 'application/json'])
            ->get('/api/contracts/'.$this->contract->getKey().'/execution')
            ->assertOk()
            ->assertJsonPath('data.pending.review_document_id', $this->draft)
            ->assertJsonPath('data.pending.document_type', 'pdf');

        $this->stageAction('manager', 'confirm', 'SBSI Review', ['submission_id' => $submission])->assertOk();

        $this->ownerPermissions = [ContractExecutionPolicy::BYPASS];
        $this->stageAction('owner', 'submit', 'Client Review')->assertOk();

        $signed = $this->stageAction('owner', 'submit', 'For Signing', [
            'method' => 'scanned_upload',
            'file' => $this->pdf(),
        ])->assertOk()->json('data');

        $pendingDocId = (string) $signed['document_id'];

        $this->withHeaders(['Authorization' => 'Bearer ceo', 'Accept' => 'application/json'])
            ->get('/api/contracts/'.$this->contract->getKey().'/execution')
            ->assertOk()
            ->assertJsonPath('data.pending.review_document_id', $pendingDocId)
            ->assertJsonPath('data.pending.document_category', 'signed')
            ->assertJsonPath('data.pending.document_name', 'contract.pdf');

        $this->withHeaders(['Authorization' => 'Bearer ceo', 'Accept' => 'application/json'])
            ->get("/api/documents/{$pendingDocId}")
            ->assertOk()
            ->assertJsonPath('data.document_id', $pendingDocId)
            ->assertJsonPath('data.doc_category', 'signed');

        $this->withHeaders(['Authorization' => 'Bearer ceo'])
            ->get("/api/documents/{$pendingDocId}/file")
            ->assertOk();
    }

    public function test_execution_submit_succeeds_even_if_notification_dispatch_fails(): void
    {
        Bus::fake([SyncContractToMeilisearch::class]);
        Http::fake([
            '*/internal/verify-token' => Http::response([
                'valid' => true,
                'user' => ['id' => 42, 'role' => 'Custom Sales', 'department' => 'Sales & Marketing', 'permissions' => ['cms.contracts.view']],
            ]),
            '*/internal/users-by-roles*' => Http::response(['data' => [['id' => 43, 'role' => 'Manager']]]),
            '*/internal/push' => Http::response(['message' => 'Gateway timeout'], 504),
        ]);

        $this->stageAction('owner', 'submit', 'SBSI Review')
            ->assertOk()
            ->assertJsonPath('data.state', 'pending');
    }

    public function test_approval_progress_marks_signed_completed_immediately_after_confirming_for_signing(): void
    {
        Bus::fake([SyncContractToMeilisearch::class]);
        $this->stageAction('owner', 'submit', 'SBSI Review')->assertOk();
        $submission = ContractExecutionEvent::where('action', 'submit')->first()->id;
        $this->stageAction('manager', 'confirm', 'SBSI Review', ['submission_id' => $submission])->assertOk();

        $this->ownerPermissions = [ContractExecutionPolicy::BYPASS];
        $this->stageAction('owner', 'submit', 'Client Review')->assertOk();

        $this->ownerPermissions = [];
        $signing = $this->stageAction('owner', 'submit', 'For Signing', [
            'method' => 'scanned_upload',
            'file' => $this->pdf(),
        ])->assertOk()->json('data');

        $this->stageAction('manager', 'confirm', 'For Signing', ['submission_id' => $signing['id']])->assertOk();

        $progress = $this->withHeaders(['Authorization' => 'Bearer owner', 'Accept' => 'application/json'])
            ->getJson('/api/contracts/'.$this->contract->getKey().'/approval-progress')
            ->assertOk()
            ->json('data.execution_stages');

        $byStage = collect($progress)->keyBy('stage');
        $this->assertSame('completed', $byStage['For Signing']['status']);
        $this->assertSame('completed', $byStage['Signed']['status']);
        $this->assertFalse($byStage['Signed']['is_current']);
        $this->assertSame([], $byStage['Signed']['reviewer_roles']);
        $this->assertSame('pending', $byStage['Notarized PDF']['status']);

        // Submitting a Notarized PDF activates the Notarized PDF node (not Signed)
        $this->stageAction('owner', 'submit', 'Signed', ['file' => $this->pdf()])->assertOk();

        $progressAfterNotarizeSubmit = $this->withHeaders(['Authorization' => 'Bearer owner', 'Accept' => 'application/json'])
            ->getJson('/api/contracts/'.$this->contract->getKey().'/approval-progress')
            ->assertOk()
            ->json('data.execution_stages');

        $byStageAfter = collect($progressAfterNotarizeSubmit)->keyBy('stage');
        $this->assertSame('completed', $byStageAfter['Signed']['status']);
        $this->assertSame('active', $byStageAfter['Notarized PDF']['status']);
        $this->assertTrue($byStageAfter['Notarized PDF']['is_current']);
    }

    private function stageAction(string $token, string $action, string $stage, array $payload = []): TestResponse
    {
        return $this->withHeaders(['Authorization' => "Bearer {$token}", 'Accept' => 'application/json'])
            ->post('/api/contracts/'.$this->contract->getKey().'/execution', $payload + [
                'action' => $action, 'stage' => $stage, 'draft_document_id' => $this->draft, 'operation_id' => (string) Str::uuid(),
            ]);
    }

    private function pdf(): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('contract.pdf', "%PDF-1.4\n%%EOF");
    }
}
