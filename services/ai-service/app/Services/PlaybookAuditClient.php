<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PlaybookAuditClient
{
    public function record(
        string $action,
        int $clauseId,
        Request $request,
        array $oldData,
        array $newData
    ): void {
        $authUser = (array) ($request->get('auth_user') ?? []);
        $first = trim((string) ($authUser['first_name'] ?? ''));
        $last = trim((string) ($authUser['last_name'] ?? ''));
        $userName = trim("{$first} {$last}");
        if ($userName === '') {
            $userName = (string) ($authUser['email'] ?? 'Admin User');
        }

        $payload = [
            'action'          => $action,
            'entity_type'     => 'PlaybookClause',
            'entity_id'       => $clauseId,
            'user_id'         => (int) $request->get('auth_id'),
            'user_name'       => $userName,
            'user_email'      => $authUser['email'] ?? null,
            'user_role'       => (string) ($request->get('auth_role') ?? ($authUser['role'] ?? 'Admin')),
            'user_department' => $authUser['department'] ?? null,
            'old_data'        => $oldData ?: null,
            'new_data'        => $newData ?: null,
        ];

        try {
            AuditLog::create($payload + ['performed_at' => now()]);
        } catch (\Throwable $e) {
            Log::warning('Failed to write local ai-service audit_logs row', ['message' => $e->getMessage()]);
        }

        $contractUrl = rtrim((string) (config('services.contract.url') ?: env('CONTRACT_SERVICE_URL', 'http://contract-management:8000/api')), '/');
        $secret = (string) (config('app.internal_service_secret') ?: env('INTERNAL_SERVICE_SECRET', ''));

        try {
            Http::withHeaders([
                'Accept'            => 'application/json',
                'X-Internal-Secret' => $secret,
            ])->timeout(4)->post("{$contractUrl}/internal/audit-event", $payload);
        } catch (\Throwable $e) {
            Log::warning('Failed to forward playbook audit event to contract-management', ['message' => $e->getMessage()]);
        }
    }
}
