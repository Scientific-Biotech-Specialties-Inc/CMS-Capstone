<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\BusinessPartner;
use App\Models\Supplier;
use App\Models\VendorReimbursement;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SermsReimbursementService
{
    /**
     * Fetches related reimbursements from SERMS and upserts them into CMS.
     * Falls back to stored CMS rows if SERMS is unreachable.
     *
     * @return array{serms_connected: bool, items: Collection<int, VendorReimbursement>, synced_at: ?string}
     */
    public function syncForVendor(string $vendorType, int $vendorId, ?string $tin, string $vendorName): array
    {
        $sermsConnected = false;
        $baseUrl = rtrim((string) config('services.serms.url'), '/');
        $secret = (string) (config('services.serms.secret') ?: config('services.internal.secret') ?: '');

        $queries = [];
        $cleanTin = $tin !== null ? trim($tin) : '';
        $cleanName = trim($vendorName);

        // Query TIN and vendor_name separately: SERMS restricts by TIN when both
        // are passed together, which hides same-merchant receipts with branch/OCR TINs.
        if ($cleanTin !== '') {
            $queries[] = ['tin' => $cleanTin];
        }
        if ($cleanName !== '') {
            $queries[] = ['vendor_name' => $cleanName];
        }

        if ($baseUrl !== '') {
            foreach ($queries as $query) {
                $rows = $this->fetchRows($baseUrl, $secret, $query, $vendorType, $vendorId);
                if ($rows !== null) {
                    $sermsConnected = true;
                    $this->upsertRows($vendorType, $vendorId, $rows);
                }
            }
        }

        $items = VendorReimbursement::query()
            ->where('vendor_type', $vendorType)
            ->where('vendor_id', $vendorId)
            ->orderByDesc('expense_date')
            ->orderByDesc('serms_reimbursement_id')
            ->get();

        $latestSync = $items->max('synced_at');

        return [
            'serms_connected' => $sermsConnected,
            'items'           => $items,
            'synced_at'       => $latestSync ? Carbon::parse($latestSync)->toISOString() : null,
        ];
    }

    /**
     * Ingests reimbursements pushed by SERMS webhook, matching active/stored
     * Suppliers and Business Partners by normalized TIN or vendor name.
     *
     * @param array<int, array<string, mixed>> $items
     * @return array{upserted: int, matched_vendors: int}
     */
    public function ingestFromWebhook(array $items): array
    {
        $suppliers = Supplier::query()->get(['supplier_id', 'supplier_name', 'tin_number']);
        $partners = BusinessPartner::query()->get(['partner_id', 'partner_name']);

        $upserted = 0;
        $matchedVendors = [];

        foreach ($items as $row) {
            if (!is_array($row) || (int) ($row['reimbursement_id'] ?? 0) <= 0) {
                continue;
            }

            $incomingTin = $this->normalizeTin($row['tin_number'] ?? null);
            $incomingName = mb_strtolower(trim((string) ($row['vendor_name'] ?? '')));

            foreach ($suppliers as $supplier) {
                $tinMatch = $incomingTin !== '' && $this->normalizeTin($supplier->tin_number) === $incomingTin;
                $nameMatch = $incomingName !== '' && mb_strtolower(trim((string) $supplier->supplier_name)) === $incomingName;
                if ($tinMatch || $nameMatch) {
                    $this->upsertRows('supplier', (int) $supplier->supplier_id, [$row]);
                    $upserted++;
                    $matchedVendors["supplier:{$supplier->supplier_id}"] = (string) $supplier->supplier_name;
                }
            }

            foreach ($partners as $partner) {
                $nameMatch = $incomingName !== '' && mb_strtolower(trim((string) $partner->partner_name)) === $incomingName;
                if ($nameMatch) {
                    $this->upsertRows('partner', (int) $partner->partner_id, [$row]);
                    $upserted++;
                    $matchedVendors["partner:{$partner->partner_id}"] = (string) $partner->partner_name;
                }
            }
        }

        if ($upserted > 0) {
            $sampleNames = implode(', ', array_slice(array_values($matchedVendors), 0, 3));
            try {
                app(NotificationService::class)->push(
                    null,
                    'serms_reimbursement_synced',
                    "SERMS synced {$upserted} reimbursement record(s)" . ($sampleNames !== '' ? " for {$sampleNames}." : '.'),
                    'Employee,Sales,Manager,Admin'
                );
            } catch (Throwable $e) {
                Log::warning('Notification push skipped after SERMS reimbursement webhook: ' . $e->getMessage());
            }
        }

        return [
            'upserted'        => $upserted,
            'matched_vendors' => count($matchedVendors),
        ];
    }

    private function normalizeTin(?string $tin): string
    {
        return preg_replace('/[^0-9]/', '', (string) $tin) ?? '';
    }

    /**
     * @param array<string, string> $query
     * @return array<int, array<string, mixed>>|null
     */
    private function fetchRows(string $baseUrl, string $secret, array $query, string $vendorType, int $vendorId): ?array
    {
        try {
            $response = Http::connectTimeout(5)
                ->timeout(10)
                ->withHeaders([
                    'Accept'            => 'application/json',
                    'X-Internal-Secret' => $secret,
                ])
                ->get("{$baseUrl}/internal/reimbursements/by-vendor", $query);

            if ($response->successful()) {
                $rows = $response->json('data');
                return is_array($rows) ? $rows : [];
            }

            Log::warning('SermsReimbursementService: non-2xx response from SERMS', [
                'status' => $response->status(),
                'vendor' => "{$vendorType}:{$vendorId}",
            ]);
        } catch (\Throwable $e) {
            Log::warning('SermsReimbursementService: SERMS unreachable, serving stored history', [
                'error'  => $e->getMessage(),
                'vendor' => "{$vendorType}:{$vendorId}",
            ]);
        }

        return null;
    }

    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function upsertRows(string $vendorType, int $vendorId, array $rows): void
    {
        $now = now();

        foreach ($rows as $row) {
            $sermsId = isset($row['reimbursement_id']) ? (int) $row['reimbursement_id'] : 0;
            if ($sermsId <= 0) {
                continue;
            }

            $amountRaw = $row['amount'] ?? 0;
            $amountFloat = is_numeric($amountRaw) ? (float) $amountRaw : 0.0;
            $safeAmount = (is_finite($amountFloat) && $amountFloat > 0)
                ? min(round($amountFloat, 2), 999999999999.99)
                : 0.0;

            $contractId = isset($row['contract_id']) && is_numeric($row['contract_id']) && (int) $row['contract_id'] > 0
                ? (int) $row['contract_id']
                : null;

            $expenseDate = null;
            if (!empty($row['expense_date'])) {
                try {
                    $expenseDate = Carbon::parse((string) $row['expense_date'])->toDateString();
                } catch (Throwable) {
                    $expenseDate = null;
                }
            }

            $sermsCreatedAt = null;
            if (!empty($row['created_at'])) {
                try {
                    $sermsCreatedAt = Carbon::parse((string) $row['created_at']);
                } catch (Throwable) {
                    $sermsCreatedAt = null;
                }
            }

            VendorReimbursement::updateOrCreate(
                [
                    'vendor_type'            => $vendorType,
                    'vendor_id'              => $vendorId,
                    'serms_reimbursement_id' => $sermsId,
                ],
                [
                    'reference_no'     => mb_substr((string) ($row['reference_no'] ?? "RMB-{$sermsId}"), 0, 100),
                    'tin_number'       => isset($row['tin_number']) ? mb_substr((string) $row['tin_number'], 0, 100) : null,
                    'vendor_name'      => mb_substr((string) ($row['vendor_name'] ?? ''), 0, 255),
                    'category'         => isset($row['category']) ? mb_substr((string) $row['category'], 0, 100) : null,
                    'description'      => isset($row['description']) ? mb_substr((string) $row['description'], 0, 2000) : null,
                    'amount'           => $safeAmount,
                    'status'           => mb_substr((string) ($row['status'] ?? 'Pending'), 0, 50),
                    'employee_name'    => isset($row['employee_name']) ? mb_substr((string) $row['employee_name'], 0, 255) : null,
                    'contract_id'      => $contractId,
                    'expense_date'     => $expenseDate,
                    'serms_created_at' => $sermsCreatedAt,
                    'synced_at'        => $now,
                ]
            );
        }
    }
}
