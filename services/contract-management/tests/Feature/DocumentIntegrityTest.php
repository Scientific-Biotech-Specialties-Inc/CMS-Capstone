<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\ContractApprovalStatus;
use App\Models\Document;
use App\Services\DocumentIntegrityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

final class DocumentIntegrityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default', 'local'));
        Http::fake([
            '*/internal/verify-token' => Http::response([
                'valid' => true,
                'user' => [
                    'id' => 42,
                    'name' => 'Jane Signer',
                    'email' => 'jane@sbsi.tech',
                    'role' => 'Manager',
                    'department' => 'Sales & Marketing',
                    'permissions' => ['cms.contracts.view', 'cms.contracts.edit', 'cms.contracts.delete'],
                ],
            ]),
        ]);
    }

    public function test_pre_linked_upload_remains_verified_after_linking_to_contract_or_amendment(): void
    {
        $disk = Storage::disk(config('filesystems.default', 'local'));
        $uuid = (string) Str::uuid();
        $path = "contracts/documents/{$uuid}.pdf";
        $disk->put($path, "%PDF-1.4\nOriginal uploaded amendment PDF\n%%EOF");

        $service = app(DocumentIntegrityService::class);
        $seal = $service->signFilePath($disk->path($path), [
            'uuid' => $uuid,
            'contract_id' => null,
            'doc_category' => 'upload',
            'signed_by' => 42,
            'signed_by_name' => 'Jane Signer',
            'signed_by_email' => 'jane@sbsi.tech',
            'signed_by_role' => 'Manager',
        ]);

        $document = Document::create([
            'contract_id' => null,
            'uuid' => $uuid,
            'file_name' => 'amendment-addendum.pdf',
            'file_path' => $path,
            'file_type' => 'pdf',
            'file_size' => 42,
            'uploaded_by' => 42,
            'uploaded_at' => now(),
            'scan_status' => 'clean',
            'content_sha256' => $seal['content_sha256'],
            'digital_signature' => $seal['digital_signature'],
            'signature_algorithm' => $seal['signature_algorithm'],
            'digital_signature_meta' => $seal['digital_signature_meta'],
        ]);

        // Simulate ContractAmendmentController linking the pre-uploaded document to a contract
        $approvedId = ContractApprovalStatus::firstOrCreate(['status_name' => 'Approved'])->approval_status_id;
        $contract = Contract::create([
            'contract_code' => 'CTR-LINK-01',
            'bp_name' => 'Linked Partner Inc.',
            'approval_status_id' => $approvedId,
            'created_by' => 42,
            'end_date' => now()->addYear(),
        ]);
        $document->update(['contract_id' => $contract->contract_id]);
        $document->refresh();

        $result = $service->verify($document);
        $this->assertSame('verified', $result['status']);
        $this->assertTrue($result['verified']);

        // Simulate behind-the-scenes file tampering on storage
        $disk->put($path, "%PDF-1.4\nTampered amendment PDF\n%%EOF");
        $tampered = $service->verify($document);
        $this->assertSame('tampered', $tampered['status']);
        $this->assertFalse($tampered['verified']);
    }

    public function test_signed_contract_blocks_direct_update_and_delete(): void
    {
        $approvedId = ContractApprovalStatus::firstOrCreate(['status_name' => 'Approved'])->approval_status_id;
        $contract = Contract::create([
            'contract_code' => 'CTR-LOCK-01',
            'bp_name' => 'Locked Partner Inc.',
            'approval_status_id' => $approvedId,
            'created_by' => 42,
            'signed_document_id' => 'signed-doc-123',
            'end_date' => now()->addYear(),
        ]);

        $this->withToken('manager')
            ->putJson("/api/contracts/{$contract->contract_code}", ['bp_name' => 'Tampered Partner'])
            ->assertStatus(409);

        $this->withToken('manager')
            ->deleteJson("/api/contracts/{$contract->contract_code}")
            ->assertStatus(409);
    }
}
