<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BusinessPartner;
use App\Models\Supplier;
use App\Services\SermsReimbursementService;
use Illuminate\Console\Command;

final class SyncSermsReimbursementsCommand extends Command
{
    protected $signature = 'serms:sync-reimbursements';

    protected $description = 'Pull reimbursements from SERMS for active suppliers and business partners as a webhook fail-safe';

    public function handle(SermsReimbursementService $service): int
    {
        if (trim((string) config('services.serms.url', '')) === '') {
            $this->warn('SERMS_SERVICE_URL is not configured; skipping reimbursement sync.');
            return self::SUCCESS;
        }

        $syncedVendors = 0;

        Supplier::query()
            ->where('status', 'Active')
            ->orderBy('supplier_id')
            ->chunkById(50, function ($suppliers) use ($service, &$syncedVendors): void {
                foreach ($suppliers as $supplier) {
                    $res = $service->syncForVendor(
                        'supplier',
                        (int) $supplier->supplier_id,
                        $supplier->tin_number,
                        (string) $supplier->supplier_name
                    );
                    if ($res['serms_connected']) {
                        $syncedVendors++;
                    }
                }
            }, 'supplier_id');

        BusinessPartner::query()
            ->where('status', 'Active')
            ->orderBy('partner_id')
            ->chunkById(50, function ($partners) use ($service, &$syncedVendors): void {
                foreach ($partners as $partner) {
                    $res = $service->syncForVendor(
                        'partner',
                        (int) $partner->partner_id,
                        $partner->tin_id,
                        (string) $partner->partner_name
                    );
                    if ($res['serms_connected']) {
                        $syncedVendors++;
                    }
                }
            }, 'partner_id');

        $this->info("Completed SERMS reimbursement reconciliation across {$syncedVendors} connected vendor sync(s).");

        return self::SUCCESS;
    }
}
