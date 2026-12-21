<?php

namespace App\Services;

use App\Models\Contract;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    protected string $baseUrl;
    protected string $secret;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) (config('services.notifications.url') ?: env('NOTIFICATION_SERVICE_URL', 'http://notification:8000/api')), '/');
        $this->secret  = (string) (config('services.internal.secret') ?: env('INTERNAL_SERVICE_SECRET', ''));
    }

    /**
     * Canonical display UID for a contract inside notification messages.
     */
    public static function contractUid(?Contract $contract, ?int $fallbackId = null): string
    {
        if ($contract) {
            $code = trim((string) ($contract->contract_code ?? ''));
            return $code !== '' ? $code : "CTR-{$contract->contract_id}";
        }

        return $fallbackId ? "CTR-{$fallbackId}" : 'Contract';
    }

    /**
     * Canonical "{UID} — {Business Partner}" label for notification messages.
     */
    public static function contractLabel(?Contract $contract, ?int $fallbackId = null): string
    {
        $uid = self::contractUid($contract, $fallbackId);
        $partner = trim((string) ($contract?->bp_name ?? ''));

        return $partner !== '' ? "{$uid} — {$partner}" : $uid;
    }

    public function push(
        ?int $contractId,
        string $type,
        string $message,
        string $targetRoles = 'Admin,Manager',
        ?int $targetUserId = null,
        bool $skipEmail = false
    ): bool {
        try {
            $payload = [
                'contract_id'       => $contractId,
                'notification_type' => $type,
                'target_roles'      => $targetRoles,
                'message'           => $message,
            ];

            if ($targetUserId !== null) {
                $payload['target_user_id'] = $targetUserId;
            }

            if ($skipEmail) {
                $payload['skip_email'] = true;
            }

            $response = Http::connectTimeout(3)->timeout(8)->withHeaders([
                'Accept'            => 'application/json',
                'X-Internal-Secret' => $this->secret,
            ])->post("{$this->baseUrl}/internal/push", $payload);

            if (!$response->successful()) {
                Log::warning('Notification push failed', [
                    'contract_id' => $contractId,
                    'type'        => $type,
                    'status'      => $response->status(),
                    'body'        => $response->body(),
                    'payload'     => $payload,
                ]);
                return false;
            }

            return true;
        } catch (\Exception $e) {
            Log::error('Notification service connection error', [
                'contract_id' => $contractId,
                'type'        => $type,
                'message'     => $e->getMessage(),
            ]);
            return false;
        }
    }
}
