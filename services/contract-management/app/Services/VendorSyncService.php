<?php

declare(strict_types=1);

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

final class VendorSyncService
{
    public function syncContractVendor(int $contractId, ?string $bpName, ?int $userId, bool $replace = true): bool
    {
        $cleanName = trim((string) $bpName);
        if ($cleanName === '') {
            return false;
        }

        // Combined single-DB fallback used by SQLite tests.
        if (Schema::hasTable('vendor_contract_associations')) {
            if ($replace) {
                DB::table('vendor_contract_associations')->where('contract_id', $contractId)->delete();
            }

            if (Schema::hasTable('business_partners')) {
                $partner = DB::table('business_partners')
                    ->whereRaw('LOWER(TRIM(partner_name)) = ?', [mb_strtolower($cleanName)])
                    ->first();

                if ($partner) {
                    DB::table('vendor_contract_associations')->updateOrInsert(
                        [
                            'vendor_type' => 'partner',
                            'vendor_id'   => $partner->partner_id,
                            'contract_id' => $contractId,
                        ],
                        [
                            'attached_by' => $userId,
                            'created_at'  => now(),
                            'updated_at'  => now(),
                        ]
                    );
                    return true;
                }
            }

            if (Schema::hasTable('suppliers')) {
                $supplier = DB::table('suppliers')
                    ->whereRaw('LOWER(TRIM(supplier_name)) = ?', [mb_strtolower($cleanName)])
                    ->first();

                if ($supplier) {
                    DB::table('vendor_contract_associations')->updateOrInsert(
                        [
                            'vendor_type' => 'supplier',
                            'vendor_id'   => $supplier->supplier_id,
                            'contract_id' => $contractId,
                        ],
                        [
                            'attached_by' => $userId,
                            'created_at'  => now(),
                            'updated_at'  => now(),
                        ]
                    );
                    return true;
                }
            }

            return false;
        }

        $baseUrl = rtrim((string) config('services.vendor.url', ''), '/');
        $secret = (string) (config('services.vendor.secret') ?: config('services.internal.secret', ''));
        if ($baseUrl === '' || $secret === '') {
            return false;
        }

        try {
            $response = Http::connectTimeout(3)->timeout(8)->withHeaders([
                'Accept'            => 'application/json',
                'X-Internal-Secret' => $secret,
            ])->post("{$baseUrl}/internal/vendor-contracts/sync", [
                'contract_id' => $contractId,
                'bp_name'     => $cleanName,
                'attached_by' => $userId,
                'replace'     => $replace,
            ]);

            if ($response->successful()) {
                return (bool) $response->json('data.linked', false);
            }

            Log::warning('Vendor contract sync HTTP failure', [
                'contract_id' => $contractId,
                'status'      => $response->status(),
                'body'        => $response->body(),
            ]);
            return false;
        } catch (\Throwable $e) {
            Log::warning('Vendor contract sync failed: ' . $e->getMessage(), [
                'contract_id' => $contractId,
            ]);
            return false;
        }
    }

    public function detachDeletedContract(int $contractId): void
    {
        if (Schema::hasTable('vendor_contract_associations')) {
            DB::table('vendor_contract_associations')->where('contract_id', $contractId)->delete();
            return;
        }

        $baseUrl = rtrim((string) config('services.vendor.url', ''), '/');
        $secret = (string) (config('services.vendor.secret') ?: config('services.internal.secret', ''));
        if ($baseUrl === '' || $secret === '') {
            return;
        }

        try {
            Http::connectTimeout(3)->timeout(8)->withHeaders([
                'Accept'            => 'application/json',
                'X-Internal-Secret' => $secret,
            ])->delete("{$baseUrl}/internal/vendor-contracts/{$contractId}");
        } catch (\Throwable $e) {
            Log::warning('Vendor contract detach sync failed: ' . $e->getMessage(), [
                'contract_id' => $contractId,
            ]);
        }
    }
}
