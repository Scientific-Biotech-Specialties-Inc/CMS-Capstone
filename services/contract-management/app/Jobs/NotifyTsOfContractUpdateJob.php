<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Models\Contract;
use App\Support\IntegrationUrl;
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
 * Notifies Technical Service (TS) when an Approved Business Partner contract is
 * created, updated, or signed so TS can immediately pull or apply the change.
 * Degrades cleanly if TS webhook routing is not configured or unavailable.
 */
class NotifyTsOfContractUpdateJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(
        public readonly int $contractId,
        public readonly string $event = 'contract.approved',
    ) {
        $this->onQueue('contract_queue');
    }

    public function handle(): void
    {
        $webhookUrl = IntegrationUrl::resolve(
            (string) config('services.ts.webhook_url', ''),
            (string) config('services.ts.base_url', ''),
            '/integrations/cms/contracts-updated'
        );

        if ($webhookUrl === '') {
            Log::info('NotifyTsOfContractUpdateJob skipped: TS_WEBHOOK_URL/TS_BASE_URL not configured.');
            return;
        }

        $contract = Contract::with(['approvalStatus', 'workflowStatus', 'region', 'category', 'product'])->find($this->contractId);
        if (!$contract || $contract->approvalStatus?->status_name !== 'Approved') {
            return;
        }

        $token = (string) (config('services.ts.outbound_key') ?: config('services.ts.inbound_key') ?: '');
        if ($token === '') {
            Log::warning('NotifyTsOfContractUpdateJob skipped: TS integration key not configured.', [
                'contract_id' => $this->contractId,
            ]);
            return;
        }
        $headers = IntegrationUrl::headers($token, $webhookUrl);
        $equipmentItems = $contract->toTsEquipmentItems();
        $primaryItem = $equipmentItems[0] ?? [];

        $payload = [
            'event'            => $this->event,
            'contract_id'      => (int) $contract->contract_id,
            'contract_code'    => $contract->contract_code,
            'bp_name'          => $contract->bp_name,
            'equipment_uid'    => $primaryItem['equipment_uid'] ?? "EQP-{$contract->contract_id}",
            'serial_number'    => $primaryItem['serial_number'] ?? $contract->serial_number,
            'item_code'        => $primaryItem['item_code'] ?? $contract->item_code,
            'equipment_name'   => $primaryItem['equipment_name'] ?? $contract->equipment_name,
            'item_type'        => $primaryItem['item_type'] ?? $contract->resolveItemType(),
            'product_category' => $primaryItem['product_category'] ?? $contract->resolveProductCategory(),
            'equipment_items'  => $equipmentItems,
            'items_count'      => count($equipmentItems),
            'sbsi_branch'      => $contract->sbsi_branch,
            'approval_status'  => $contract->approvalStatus?->status_name,
            'workflow_status'  => $contract->workflowStatus?->status_name,
            'start_date'       => $contract->start_date?->toDateString(),
            'end_date'         => $contract->end_date?->toDateString(),
            'timestamp'        => now()->toIso8601String(),
        ];

        try {
            $response = Http::connectTimeout(5)->timeout(10)->withHeaders($headers)->post($webhookUrl, $payload);

            if ($response->failed()) {
                Log::warning('NotifyTsOfContractUpdateJob failed HTTP response', [
                    'contract_id' => $this->contractId,
                    'status'      => $response->status(),
                    'url'         => $webhookUrl,
                ]);
            }
        } catch (ConnectionException $e) {
            Log::warning('NotifyTsOfContractUpdateJob skipped: TS unreachable', [
                'contract_id' => $this->contractId,
                'url'         => $webhookUrl,
                'error'       => $e->getMessage(),
            ]);
        } catch (Throwable $e) {
            Log::warning('NotifyTsOfContractUpdateJob skipped after unexpected error', [
                'contract_id' => $this->contractId,
                'url'         => $webhookUrl,
                'error'       => $e->getMessage(),
            ]);
        }
    }
}
