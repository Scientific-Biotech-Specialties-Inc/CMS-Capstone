<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Document;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class DocumentStorageAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default', 'local'));
    }

    public function test_contract_and_internal_document_endpoints_expose_file_available_flag(): void
    {
        $disk = config('filesystems.default', 'local');
        Storage::disk($disk)->put('contracts/documents/present.pdf', '%PDF-1.4 ok');

        $contract = Contract::create([
            'bp_name' => 'Test Partner',
            'created_by' => 42,
            'approval_status_id' => 1,
            'end_date' => now()->addYear(),
        ]);

        $present = Document::create([
            'contract_id' => $contract->contract_id,
            'file_name' => 'present.pdf',
            'file_path' => 'contracts/documents/present.pdf',
            'file_type' => 'pdf',
            'file_size' => 12,
            'uploaded_by' => 42,
            'uploaded_at' => now(),
            'scan_status' => 'clean',
        ]);

        $missing = Document::create([
            'contract_id' => $contract->contract_id,
            'file_name' => 'missing.pdf',
            'file_path' => 'contracts/documents/missing.pdf',
            'file_type' => 'pdf',
            'file_size' => 12,
            'uploaded_by' => 42,
            'uploaded_at' => now(),
            'scan_status' => 'clean',
        ]);

        Http::fake([
            '*/internal/verify-token' => Http::response([
                'valid' => true,
                'user' => ['id' => 42, 'role' => 'Manager', 'permissions' => ['cms.contracts.view']],
            ]),
        ]);

        $res = $this->withHeaders(['Authorization' => 'Bearer tok', 'Accept' => 'application/json'])
            ->get("/api/contracts/{$contract->contract_id}")
            ->assertOk();

        $docs = collect($res->json('data.documents'))->keyBy('document_id');
        $this->assertTrue($docs[(string) $present->getKey()]['file_available']);
        $this->assertFalse($docs[(string) $missing->getKey()]['file_available']);

        $internalSecret = (string) (env('INTERNAL_SERVICE_SECRET') ?: env('SERMS_INTERNAL_SECRET', ''));
        $internalRes = $this->withHeaders(['X-Internal-Secret' => $internalSecret])
            ->getJson("/api/internal/contracts/{$contract->contract_id}/documents")
            ->assertOk();

        $internalDocs = collect($internalRes->json('data'))->keyBy('document_id');
        $this->assertTrue($internalDocs[(string) $present->getKey()]['file_available']);
        $this->assertFalse($internalDocs[(string) $missing->getKey()]['file_available']);
    }

    public function test_documents_audit_command_marks_missing_files_and_prunes_stale_orphans(): void
    {
        $disk = config('filesystems.default', 'local');
        Storage::disk($disk)->put('contracts/documents/orphan.pdf', '%PDF-1.4 orphan');

        $contract = Contract::create([
            'bp_name' => 'Audit Partner',
            'created_by' => 42,
            'approval_status_id' => 1,
            'end_date' => now()->addYear(),
        ]);

        $missing = Document::create([
            'contract_id' => $contract->contract_id,
            'file_name' => 'gone.pdf',
            'file_path' => 'contracts/documents/gone.pdf',
            'file_type' => 'pdf',
            'file_size' => 10,
            'uploaded_by' => 42,
            'uploaded_at' => now()->subDays(2),
            'scan_status' => 'clean',
        ]);

        $staleOrphan = Document::create([
            'contract_id' => null,
            'file_name' => 'orphan.pdf',
            'file_path' => 'contracts/documents/orphan.pdf',
            'file_type' => 'pdf',
            'file_size' => 15,
            'uploaded_by' => 42,
            'uploaded_at' => now()->subHours(48),
            'scan_status' => 'clean',
        ]);

        $this->artisan('documents:audit', ['--fix' => true, '--hours' => 24])
            ->expectsOutputToContain('missing_files=1 stale_orphans=1 pruned=1')
            ->assertExitCode(0);

        $this->assertSame('missing', $missing->fresh()->file_status);
        $this->assertNull(Document::find($staleOrphan->getKey()));
        $this->assertFalse(Storage::disk($disk)->exists('contracts/documents/orphan.pdf'));
    }
}
