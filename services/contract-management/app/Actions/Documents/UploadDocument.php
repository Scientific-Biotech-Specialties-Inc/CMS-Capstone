<?php

declare(strict_types=1);

namespace App\Actions\Documents;

use App\Models\Document;
use App\Payloads\Documents\UploadDocumentPayload;
use App\Payloads\Documents\UploadDocumentResult;
use App\Services\AuditLogService;
use App\Services\DocumentIntegrityService;
use App\Jobs\ScanUploadedDocument;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final readonly class UploadDocument
{
    public function __construct(
        private AuditLogService $auditLogService,
        private DocumentIntegrityService $integrityService,
    ) {}

    /**
     * Handle the document upload logic.
     *
     * @throws ValidationException
     */
    public function handle(UploadDocumentPayload $payload): UploadDocumentResult
    {
        if ($payload->replacesDocumentId !== null) {
            $replaced = Document::find($payload->replacesDocumentId);
            if ($replaced && in_array($replaced->doc_category, ['signed', 'notarized'], true)) {
                throw ValidationException::withMessages([
                    'replaces_document_id' => ['Signed or notarized documents cannot be replaced or edited.'],
                ]);
            }
        }

        // 1. Generate UUID and store file using default filesystem disk (object storage abstraction)
        $disk = config('filesystems.default', 'local');
        $uuid = (string) \Illuminate\Support\Str::uuid();
        $extension = strtolower($payload->file->getClientOriginalExtension());
        $filename = "{$uuid}.{$extension}";
        
        $expectedSize = $payload->file->getSize();
        $path = Storage::disk($disk)->putFileAs('contracts/documents', $payload->file, $filename);

        $storedOk = $path
            && Storage::disk($disk)->exists($path)
            && ($expectedSize === false || $expectedSize === 0 || Storage::disk($disk)->size($path) === $expectedSize);

        if (!$storedOk) {
            if ($path) {
                Storage::disk($disk)->delete($path);
            }
            throw ValidationException::withMessages([
                'file' => ['Failed to verify the uploaded file in storage. Please try again.'],
            ]);
        }

        // Generate accessible URL
        $url = Storage::disk($disk)->url($path);

        $uploadedBy = request()->get('auth_id');
        $uploadedAt = now();

        $seal = $this->integrityService->signFilePath($payload->file->getRealPath(), [
            'uuid' => $uuid,
            'contract_id' => $payload->contractId,
            'doc_category' => 'upload',
            'signed_by' => $uploadedBy,
            'signed_by_name' => request()->get('auth_name'),
            'signed_by_email' => request()->get('auth_email'),
            'signed_by_role' => request()->get('auth_role'),
            'signed_at' => $uploadedAt->toISOString(),
        ]);

        // 2. Store metadata record in MongoDB
        $document = Document::create([
            'contract_id' => $payload->contractId,
            'uuid' => $uuid,
            'file_name' => $payload->file->getClientOriginalName(),
            'file_path' => $path,
            'document_url' => $url,
            'file_type' => $extension,
            'file_size' => $payload->file->getSize(),
            'uploaded_by' => $uploadedBy,
            'uploaded_at' => $uploadedAt,
            'scan_status' => 'pending',
            'content_sha256' => $seal['content_sha256'],
            'digital_signature' => $seal['digital_signature'],
            'signature_algorithm' => $seal['signature_algorithm'],
            'digital_signature_meta' => $seal['digital_signature_meta'],
            'replaces_document_id' => $payload->replacesDocumentId,
            'editor_html' => $payload->editorHtml,
        ]);

        // 3. Dispatch async ClamAV scan job
        ScanUploadedDocument::dispatch((string) $document->getKey(), $path);

        // 4. Audit Log Hook on Document Upload
        $this->auditLogService->log(
            'document_uploaded',
            'Document',
            (string) $document->getKey(),
            $uploadedBy,
            [],
            $document->toArray()
        );

        return new UploadDocumentResult($document, null);
    }
}
