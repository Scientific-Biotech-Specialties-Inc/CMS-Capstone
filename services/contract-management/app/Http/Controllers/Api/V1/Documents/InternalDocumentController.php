<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Documents;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Services\MalwareScannerService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Internal, X-Internal-Secret-authenticated endpoints used by ai-service's
 * RAG risk-assessment pipeline (Feature 1) to fetch a contract's documents
 * and raw file bytes for text extraction. No user token needed — this is
 * service-to-service only, matching the pattern already used for
 * /internal/audit-event and other services' internal.secret routes.
 */
final class InternalDocumentController extends Controller
{
    public function __construct(
        private readonly MalwareScannerService $scanner,
    ) {}

    /**
     * GET /internal/contracts/{contractId}/documents
     */
    public function listForContract(Request $request, $contractId)
    {
        $numericId = is_numeric($contractId) ? (int) $contractId : null;
        if (!$numericId) {
            $contract = \App\Models\Contract::where('contract_code', $contractId)->first();
            $numericId = $contract?->contract_id;
        }

        if (!$numericId) {
            return response()->json(['data' => []]);
        }

        $allowedStatuses = ['clean', 'unavailable', 'skipped'];
        if (!$this->scanner->isAvailable()) {
            $allowedStatuses[] = 'pending';
        }

        $documents = Document::where('contract_id', $numericId)
            ->whereIn('scan_status', $allowedStatuses)
            ->get(['_id', 'file_name', 'file_type', 'file_path']);

        return response()->json([
            'data' => $documents->map(fn ($d) => [
                'document_id'    => (string) $d->getKey(),
                'file_name'      => $d->file_name,
                'file_type'      => $d->file_type,
                'file_available' => $d->hasFileOnDisk(),
            ])->values(),
        ]);
    }

    /**
     * GET /internal/documents/{id}/file — streams the raw file bytes.
     */
    public function file(Request $request, string $id)
    {
        $document = Document::find($id);
        if (!$document) {
            return response()->json(['message' => 'Document not found.'], 404);
        }

        if ($blocked = DownloadController::scanGateError($document, $this->scanner)) {
            return $blocked;
        }

        $disk = config('filesystems.default', 'local');
        $path = $document->file_path;

        if (!$path || !Storage::disk($disk)->exists($path)) {
            return response()->json(['message' => 'File not found on storage disk.'], 404);
        }

        return Storage::disk($disk)->response($path, $document->file_name);
    }

    /**
     * GET /internal/documents/{id} — fetches document metadata.
     */
    public function show(Request $request, string $id)
    {
        $document = Document::find($id);
        if (!$document) {
            return response()->json(['message' => 'Document not found.'], 404);
        }

        $contractCreatedBy = null;
        if ($document->contract_id !== null) {
            $contractCreatedBy = \App\Models\Contract::where('contract_id', $document->contract_id)->value('created_by');
        }

        return response()->json([
            'data' => [
                'document_id'         => (string) $document->getKey(),
                'file_name'           => $document->file_name,
                'file_type'           => $document->file_type,
                'contract_id'         => $document->contract_id,
                'uploaded_by'         => $document->uploaded_by,
                'contract_created_by' => $contractCreatedBy,
            ],
        ]);
    }
}
