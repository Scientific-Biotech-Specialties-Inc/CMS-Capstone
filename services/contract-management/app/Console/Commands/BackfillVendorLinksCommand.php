<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Contract;
use App\Services\VendorSyncService;
use Illuminate\Console\Command;

final class BackfillVendorLinksCommand extends Command
{
    protected $signature = 'contracts:backfill-vendor-links';
    protected $description = 'Synchronize existing contracts to matching business partners or suppliers in vendor-management.';

    public function handle(VendorSyncService $vendorSync): int
    {
        $total = 0;
        $linked = 0;

        Contract::select(['contract_id', 'bp_name', 'created_by'])
            ->orderBy('contract_id')
            ->chunkById(100, function ($contracts) use ($vendorSync, &$total, &$linked): void {
                foreach ($contracts as $contract) {
                    $total++;
                    if ($vendorSync->syncContractVendor(
                        (int) $contract->contract_id,
                        $contract->bp_name,
                        $contract->created_by ? (int) $contract->created_by : null,
                        replace: false
                    )) {
                        $linked++;
                    }
                }
            }, 'contract_id');

        $this->info("Scanned {$total} contract(s); linked {$linked} matching vendor association(s).");

        return self::SUCCESS;
    }
}
