<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Documents;

use App\Actions\Contracts\ApplyExecutionAction;
use App\Http\Controllers\Controller;
use App\Models\Contract;
use App\Models\Document;
use App\Policies\ContractExecutionPolicy;
use App\Services\DocumentIntegrityService;
use App\Services\MalwareScannerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

final class DownloadController extends Controller
{
    public function __construct(
        private readonly MalwareScannerService $scanner,
        private readonly ApplyExecutionAction $execution,
        private readonly ContractExecutionPolicy $executionPolicy,
        private readonly DocumentIntegrityService $integrity,
    ) {}

    /**
     * Block infected files always; block pending files only while ClamAV is running.
     */
    public static function scanGateError(Document $document, MalwareScannerService $scanner): ?JsonResponse
    {
        if ($document->scan_status === 'infected') {
            return response()->json(['message' => 'File quarantined due to security threat.'], 403);
        }

        if ($document->scan_status === 'pending' && $scanner->isAvailable()) {
            return response()->json(['message' => 'File is still being scanned for malware. Try again shortly.'], 409);
        }

        return null;
    }

    /**
     * Sales/Employee may only download documents belonging to contracts they
     * created (mirrors ContractController::show/update). Documents not linked
     * to a contract fall back to the uploader, so pre-link uploads stay
     * downloadable by the person who uploaded them.
     */
    private function forbidUnlessOwned(Request $request, Document $document): ?JsonResponse
    {
        $role = $request->get('auth_role');

        if (!in_array($role, ['Sales', 'Employee'], true)) {
            return null;
        }

        $contract = null;
        $ownerId = null;
        if ($document->contract_id !== null) {
            $contract = Contract::with('workflowStatus')->where('contract_id', $document->contract_id)->first();
            $ownerId = $contract?->created_by;
        }
        if ($contract?->workflowStatus && $this->executionPolicy->canConfirm(
            $request,
            $this->execution->reviewers($contract),
            $contract->workflowStatus->status_name
        )) {
            return null;
        }
        if ($ownerId === null) {
            $ownerId = $document->uploaded_by;
        }

        if ($ownerId === null || (int) $ownerId !== (int) $request->get('auth_id')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        return null;
    }

    /**
     * Return safe document metadata so execution reviewers can preview pending submissions.
     */
    public function metadata(Request $request, string $id): JsonResponse
    {
        $document = Document::findOrFail($id);

        if ($denied = $this->forbidUnlessOwned($request, $document)) {
            return $denied;
        }

        return response()->json([
            'data' => [
                'document_id' => (string) $document->getKey(),
                'contract_id' => $document->contract_id,
                'file_name' => $document->file_name,
                'file_type' => $document->file_type,
                'file_size' => $document->file_size,
                'doc_category' => $document->doc_category,
                'file_available' => $document->hasFileOnDisk(),
                'file_status' => $document->file_status,
            ],
        ]);
    }

    /**
     * Serve the document file.
     */
    public function show(Request $request, string $id)
    {
        $document = Document::findOrFail($id);

        if ($denied = $this->forbidUnlessOwned($request, $document)) {
            return $denied;
        }

        if ($blocked = self::scanGateError($document, $this->scanner)) {
            return $blocked;
        }

        $disk = config('filesystems.default', 'local');

        if (!$document->file_path || !Storage::disk($disk)->exists($document->file_path)) {
            return response()->json(['message' => 'File not found on storage disk.'], 404);
        }

        return Storage::disk($disk)->response($document->file_path, $document->file_name);
    }

    /**
     * Verify document cryptographic integrity (SHA-256 + HMAC-SHA256 digital signature seal).
     */
    public function verify(Request $request, string $id): JsonResponse
    {
        $document = Document::findOrFail($id);

        if ($denied = $this->forbidUnlessOwned($request, $document)) {
            return $denied;
        }

        return response()->json([
            'data' => $this->integrity->verify($document),
        ]);
    }

    /**
     * Generate a pre-signed URL for secure document download.
     */
    public function presignedUrl(Request $request, string $id)
    {
        $document = Document::findOrFail($id);

        if ($denied = $this->forbidUnlessOwned($request, $document)) {
            return $denied;
        }

        if ($blocked = self::scanGateError($document, $this->scanner)) {
            return $blocked;
        }

        $disk = config('filesystems.default', 'local');

        if (!$document->file_path || !Storage::disk($disk)->exists($document->file_path)) {
            return response()->json(['message' => 'File not found on storage disk.'], 404);
        }

        // Generate pre-signed temporary URL valid for 15 minutes
        $expiration = now()->addMinutes(15);
        $url = Storage::disk($disk)->temporaryUrl($document->file_path, $expiration);

        return response()->json([
            'document_id' => (string) $document->getKey(),
            'file_name' => $document->file_name,
            'presigned_url' => $url,
            'expires_at' => $expiration->toISOString(),
        ]);
    }
}
