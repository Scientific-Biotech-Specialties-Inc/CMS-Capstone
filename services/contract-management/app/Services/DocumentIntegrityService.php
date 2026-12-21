<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Document;
use Illuminate\Support\Facades\Storage;

final readonly class DocumentIntegrityService
{
    public const ALGORITHM = 'HMAC-SHA256';
    public const ISSUER = 'SBSI Contract Management System';

    /**
     * Compute SHA-256 content hash and HMAC-SHA256 digital signature seal for a stored file.
     *
     * @param  array{uuid: string, contract_id?: int|string|null, doc_category?: string|null, signed_by?: int|string|null, signed_by_name?: string|null, signed_by_email?: string|null, signed_by_role?: string|null, signed_at?: string|null}  $context
     * @return array{content_sha256: string, digital_signature: string, signature_algorithm: string, digital_signature_meta: array<string, mixed>}
     */
    public function signFilePath(string $absolutePath, array $context): array
    {
        $contentSha256 = hash_file('sha256', $absolutePath);
        if ($contentSha256 === false) {
            throw new \RuntimeException('Failed to compute SHA-256 digest for document.');
        }

        $signedAt = $context['signed_at'] ?? now()->toISOString();
        $canonicalPayload = $this->canonicalPayload(
            uuid: (string) ($context['uuid'] ?? ''),
            contractId: isset($context['contract_id']) ? (string) $context['contract_id'] : '',
            contentSha256: $contentSha256,
            signedBy: isset($context['signed_by']) ? (string) $context['signed_by'] : '',
            signedAt: $signedAt,
            docCategory: (string) ($context['doc_category'] ?? 'upload'),
        );

        $signature = hash_hmac('sha256', $canonicalPayload, $this->signingKey());

        return [
            'content_sha256' => $contentSha256,
            'digital_signature' => $signature,
            'signature_algorithm' => self::ALGORITHM,
            'digital_signature_meta' => [
                'issuer' => self::ISSUER,
                'algorithm' => self::ALGORITHM,
                'uuid' => (string) ($context['uuid'] ?? ''),
                'contract_id' => isset($context['contract_id']) ? (string) $context['contract_id'] : null,
                'doc_category' => (string) ($context['doc_category'] ?? 'upload'),
                'signed_by' => $context['signed_by'] ?? null,
                'signed_by_name' => $context['signed_by_name'] ?? null,
                'signed_by_email' => $context['signed_by_email'] ?? null,
                'signed_by_role' => $context['signed_by_role'] ?? null,
                'signed_at' => $signedAt,
            ],
        ];
    }

    /**
     * Compute SHA-256 digest for an existing Document on storage disk, or null if unavailable.
     */
    public function hashStoredDocument(?Document $document): ?string
    {
        if (!$document || !$document->file_path) {
            return null;
        }

        $diskName = config('filesystems.default', 'local');
        $disk = Storage::disk($diskName);
        if (!$disk->exists($document->file_path)) {
            return null;
        }

        $stream = $disk->readStream($document->file_path);
        if (!is_resource($stream)) {
            return null;
        }

        try {
            $ctx = hash_init('sha256');
            hash_update_stream($ctx, $stream);
            return hash_final($ctx);
        } finally {
            fclose($stream);
        }
    }

    /**
     * Re-hash the stored document and verify both content SHA-256 and HMAC digital signature seal.
     *
     * @return array<string, mixed>
     */
    public function verify(Document $document): array
    {
        $isLegalBinding = in_array($document->doc_category, ['signed', 'notarized'], true);
        $meta = is_array($document->digital_signature_meta) ? $document->digital_signature_meta : [];
        $evidence = is_array($document->signature_evidence) ? $document->signature_evidence : null;
        $storedSha256 = $document->content_sha256 ?: ($evidence['sha256'] ?? null);
        $storedSignature = $document->digital_signature;

        $computedSha256 = $this->hashStoredDocument($document);

        if ($computedSha256 === null) {
            return [
                'document_id' => (string) $document->getKey(),
                'status' => 'missing',
                'verified' => false,
                'legal_binding' => $isLegalBinding,
                'doc_category' => $document->doc_category ?? 'upload',
                'content_sha256' => $storedSha256,
                'computed_sha256' => null,
                'digital_signature' => $storedSignature,
                'signature_algorithm' => $document->signature_algorithm ?? ($storedSignature ? self::ALGORITHM : null),
                'issuer' => $meta['issuer'] ?? self::ISSUER,
                'signed_at' => $meta['signed_at'] ?? ($evidence['signed_at'] ?? $document->uploaded_at?->toISOString()),
                'signed_by' => $meta['signed_by'] ?? $document->uploaded_by,
                'signed_by_name' => $meta['signed_by_name'] ?? ($evidence['signer_name'] ?? null),
                'signed_by_email' => $meta['signed_by_email'] ?? ($evidence['signer_email'] ?? null),
                'signed_by_role' => $meta['signed_by_role'] ?? ($evidence['signer_role'] ?? null),
                'signature_evidence' => $evidence,
            ];
        }

        // Legacy documents uploaded before integrity sealing was introduced
        if (!$storedSha256 && !$storedSignature) {
            return [
                'document_id' => (string) $document->getKey(),
                'status' => 'unsealed',
                'verified' => false,
                'legal_binding' => $isLegalBinding,
                'doc_category' => $document->doc_category ?? 'upload',
                'content_sha256' => null,
                'computed_sha256' => $computedSha256,
                'digital_signature' => null,
                'signature_algorithm' => null,
                'issuer' => self::ISSUER,
                'signed_at' => $document->uploaded_at?->toISOString(),
                'signed_by' => $document->uploaded_by,
                'signed_by_name' => $evidence['signer_name'] ?? null,
                'signed_by_email' => $evidence['signer_email'] ?? null,
                'signed_by_role' => $evidence['signer_role'] ?? null,
                'signature_evidence' => $evidence,
            ];
        }

        $hashMatches = is_string($storedSha256) && hash_equals($storedSha256, $computedSha256);

        $sealMatches = true;
        if (is_string($storedSignature) && $storedSignature !== '') {
            $sealedContractId = array_key_exists('contract_id', $meta)
                ? (string) ($meta['contract_id'] ?? '')
                : ($document->contract_id !== null ? (string) $document->contract_id : '');
            $sealedSignedBy = array_key_exists('signed_by', $meta)
                ? (string) ($meta['signed_by'] ?? '')
                : ($document->uploaded_by !== null ? (string) $document->uploaded_by : '');

            $expectedPayload = $this->canonicalPayload(
                uuid: (string) ($meta['uuid'] ?? $document->uuid ?? ''),
                contractId: $sealedContractId,
                contentSha256: $computedSha256,
                signedBy: $sealedSignedBy,
                signedAt: (string) ($meta['signed_at'] ?? ''),
                docCategory: (string) ($meta['doc_category'] ?? $document->doc_category ?? 'upload'),
            );
            $expectedSignature = hash_hmac('sha256', $expectedPayload, $this->signingKey());
            $sealMatches = hash_equals($storedSignature, $expectedSignature);
        }

        $isVerified = $hashMatches && $sealMatches;

        return [
            'document_id' => (string) $document->getKey(),
            'status' => $isVerified ? 'verified' : 'tampered',
            'verified' => $isVerified,
            'legal_binding' => $isLegalBinding,
            'doc_category' => $document->doc_category ?? 'upload',
            'content_sha256' => $storedSha256,
            'computed_sha256' => $computedSha256,
            'digital_signature' => $storedSignature,
            'signature_algorithm' => $document->signature_algorithm ?? ($storedSignature ? self::ALGORITHM : 'SHA-256'),
            'issuer' => $meta['issuer'] ?? self::ISSUER,
            'signed_at' => $meta['signed_at'] ?? ($evidence['signed_at'] ?? $document->uploaded_at?->toISOString()),
            'signed_by' => $meta['signed_by'] ?? $document->uploaded_by,
            'signed_by_name' => $meta['signed_by_name'] ?? ($evidence['signer_name'] ?? null),
            'signed_by_email' => $meta['signed_by_email'] ?? ($evidence['signer_email'] ?? null),
            'signed_by_role' => $meta['signed_by_role'] ?? ($evidence['signer_role'] ?? null),
            'signature_evidence' => $evidence,
        ];
    }

    private function canonicalPayload(
        string $uuid,
        string $contractId,
        string $contentSha256,
        string $signedBy,
        string $signedAt,
        string $docCategory,
    ): string {
        return implode('|', [
            self::ISSUER,
            $uuid,
            $contractId,
            $docCategory,
            $contentSha256,
            $signedBy,
            $signedAt,
        ]);
    }

    private function signingKey(): string
    {
        $key = (string) config('app.key', '');
        if (str_starts_with($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            if ($decoded !== false) {
                return $decoded;
            }
        }

        return $key !== '' ? $key : 'cms-fallback-integrity-key';
    }
}
