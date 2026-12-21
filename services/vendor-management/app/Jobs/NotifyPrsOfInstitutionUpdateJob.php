<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\BusinessPartner;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Notifies PRS when a Business Partner institution or its branches are created/updated.
 * Degrades cleanly if PRS has not enabled its CMS institutions endpoint yet.
 */
class NotifyPrsOfInstitutionUpdateJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public readonly int $partnerId,
        public readonly string $event = 'institution.upserted',
    ) {}

    public function handle(): void
    {
        $explicitUrl = trim((string) config('services.prs.institutions_url', ''));
        $baseUrl = rtrim(trim((string) config('services.prs.base_url', '')), '/');

        if ($explicitUrl !== '') {
            $url = $explicitUrl;
        } elseif ($baseUrl !== '') {
            $path = (string) parse_url($baseUrl, PHP_URL_PATH);
            $url = preg_match('#/api(?:/[^/]+)?$#', $path)
                ? "{$baseUrl}/integrations/cms/institutions"
                : "{$baseUrl}/api/integrations/cms/institutions";
        } else {
            Log::info('NotifyPrsOfInstitutionUpdateJob skipped: PRS_INSTITUTIONS_URL/PRS_BASE_URL not configured.');
            return;
        }

        $partner = BusinessPartner::with('branches')->find($this->partnerId);
        if (!$partner) {
            return;
        }

        $token = (string) (config('services.prs.outbound_key') ?: config('services.prs.inbound_key') ?: '');
        $headers = ['Accept' => 'application/json'];
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        if ($host !== '' && str_contains($host, 'ngrok')) {
            $headers['ngrok-skip-browser-warning'] = 'true';
        }
        if ($token !== '') {
            $headers['Authorization'] = "Bearer {$token}";
            $headers['X-Integration-Secret'] = $token;
        }

        try {
            $response = Http::connectTimeout(5)->timeout(10)->withHeaders($headers)->post($url, [
                'event'       => $this->event,
                'institution' => $partner->toPrsInstitutionPayload(),
                'timestamp'   => now()->toIso8601String(),
            ]);

            if ($response->failed()) {
                Log::warning('NotifyPrsOfInstitutionUpdateJob failed HTTP response', [
                    'partner_id' => $this->partnerId,
                    'status'     => $response->status(),
                    'url'        => $url,
                ]);
            }
        } catch (ConnectionException $e) {
            Log::warning('NotifyPrsOfInstitutionUpdateJob skipped: PRS unreachable', [
                'partner_id' => $this->partnerId,
                'url'        => $url,
                'error'      => $e->getMessage(),
            ]);
        } catch (Throwable $e) {
            Log::warning('NotifyPrsOfInstitutionUpdateJob skipped after unexpected error', [
                'partner_id' => $this->partnerId,
                'url'        => $url,
                'error'      => $e->getMessage(),
            ]);
        }
    }
}
