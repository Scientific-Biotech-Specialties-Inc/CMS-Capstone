<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Feature 4: internal client pulling metrics snapshots from each source
 * service via X-Internal-Secret-authenticated HTTP calls — not
 * cross-database joins, preserving the existing schema-isolation design
 * (Analytics/AI/each service intentionally live in separate database
 * engines/schemas).
 */
class MetricsClient
{
    protected string $secret;
    protected string $sermsSecret;
    protected string $contractServiceUrl;
    protected string $vendorServiceUrl;
    protected string $notificationServiceUrl;
    protected string $aiServiceUrl;
    protected string $sermsServiceUrl;

    public function __construct()
    {
        $this->secret                 = (string) (env('INTERNAL_SERVICE_SECRET', '') ?: config('services.internal.secret', ''));
        $this->sermsSecret            = (string) (env('SERMS_INTERNAL_SECRET', '') ?: config('services.serms.secret', '') ?: $this->secret);
        $this->contractServiceUrl     = rtrim((string) (env('CONTRACT_SERVICE_URL', '') ?: config('services.contract.url', 'http://contract-management:8000/api')), '/');
        $this->vendorServiceUrl       = rtrim((string) (env('VENDOR_SERVICE_URL', '') ?: config('services.vendor.url', 'http://vendor-management:8000/api')), '/');
        $this->notificationServiceUrl = rtrim((string) (env('NOTIFICATION_SERVICE_URL', '') ?: config('services.notification.url', 'http://notification:8000/api')), '/');
        $this->aiServiceUrl           = rtrim((string) (env('AI_SERVICE_URL', '') ?: config('services.ai.url', 'http://ai-service:8000/api')), '/');
        $this->sermsServiceUrl        = rtrim((string) (env('SERMS_SERVICE_URL', '') ?: config('services.serms.url', 'http://serms-service:8000/api')), '/');
    }

    public function contractMetrics(): ?array
    {
        return $this->getJson("{$this->contractServiceUrl}/internal/metrics/contracts");
    }

    public function contractsBySegment(): ?array
    {
        return $this->getJson("{$this->contractServiceUrl}/internal/metrics/contracts/by-segment");
    }

    public function vendorMetrics(): ?array
    {
        return $this->getJson("{$this->vendorServiceUrl}/internal/metrics/vendors");
    }

    public function notificationMetrics(): ?array
    {
        return $this->getJson("{$this->notificationServiceUrl}/internal/metrics/notifications");
    }

    public function aiMetrics(): ?array
    {
        return $this->getJson("{$this->aiServiceUrl}/internal/metrics/ai");
    }

    public function activeContracts(bool $includePending = false): ?array
    {
        $query = $includePending ? '?include_pending=1' : '';
        return $this->getJson("{$this->contractServiceUrl}/internal/contracts/active{$query}");
    }

    public function sermsExpensesByContract(): ?array
    {
        if ($this->sermsServiceUrl === '') {
            return null;
        }

        return $this->getJson("{$this->sermsServiceUrl}/internal/expenses/by-contract", $this->sermsSecret);
    }

    public function sermsContractExpenses(int $contractId): ?array
    {
        if ($this->sermsServiceUrl === '') {
            return null;
        }

        return $this->getJson("{$this->sermsServiceUrl}/internal/contracts/{$contractId}/expenses", $this->sermsSecret);
    }

    protected function getJson(string $url, ?string $secretOverride = null): ?array
    {
        if (trim($url) === '') {
            return null;
        }

        try {
            $response = Http::connectTimeout(5)
                ->timeout(10)
                ->withHeaders([
                    'Accept'            => 'application/json',
                    'X-Internal-Secret' => $secretOverride ?? $this->secret,
                ])
                ->get($url);

            if (!$response->successful()) {
                Log::warning('MetricsClient: request failed', ['url' => $url, 'status' => $response->status()]);
                return null;
            }

            return $response->json();
        } catch (\Throwable $e) {
            Log::error('MetricsClient: connection error', ['url' => $url, 'message' => $e->getMessage()]);
            return null;
        }
    }
}
