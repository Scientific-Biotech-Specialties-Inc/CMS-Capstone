<?php

namespace App\Console\Commands;

use App\Models\Contract;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Console\Command;

class CheckExpiringContracts extends Command
{
    protected $signature   = 'contracts:check-expiry';
    protected $description = 'Push expiry notifications for contracts expiring in 90, 30, 1, or 0 day(s).';

    public function handle(NotificationService $notif): int
    {
        $today = Carbon::today();

        $contracts = Contract::dateMonitored()->whereDate('end_date', '>=', $today)
            ->whereDate('end_date', '<=', $today->copy()->addDays(90))
            ->get();

        $pushed = 0;

        foreach ($contracts as $contract) {
            $date      = $contract->end_date->format('M d, Y');
            $uid       = NotificationService::contractUid($contract);
            $daysLeft  = (int) $today->diffInDays($contract->end_date);
            $totalDays = $contract->start_date ? (int) $contract->start_date->diffInDays($contract->end_date) : null;
            $isShort   = $totalDays !== null && $totalDays < 7;

            // Minimum-duration contracts (< 7 days) skip advance expiry emails;
            // only send an in-system notification on the day they expire.
            if ($isShort && $daysLeft > 0) {
                continue;
            }

            if ($daysLeft === 0) {
                $type      = 'expiry_0';
                $phrase    = 'is expiring today';
                $skipEmail = $isShort;
            } elseif ($daysLeft === 1) {
                $type      = 'expiry_1';
                $phrase    = 'is expiring tomorrow';
                $skipEmail = false;
            } elseif ($daysLeft <= 30) {
                $type      = 'expiry_30';
                $phrase    = 'is less than a month away from expiring';
                $skipEmail = false;
            } else {
                $type      = 'expiry_90';
                $phrase    = 'is less than 90 days away from expiring';
                $skipEmail = false;
            }

            $message      = "{$uid} {$phrase} (on {$date}).";
            $salesMessage = "Your contract {$uid} {$phrase} (on {$date}).";

            // Role groupings mirror the frontend router's layout access rules (router/index.ts):
            // /manager -> Manager, /sales -> Sales, Employee, Finance
            $okBroadcast = $notif->push($contract->contract_id, $type, $message, 'Admin,Manager', null, $skipEmail);
            $okSales     = $notif->push($contract->contract_id, $type, $salesMessage, 'Sales,Employee,Finance', (int) $contract->created_by, $skipEmail);

            if ($okBroadcast || $okSales) {
                $pushed++;
                $this->line("  Sent [{$type}] for {$uid} (skip_email=" . ($skipEmail ? 'true' : 'false') . ')');
            }
        }

        $this->info("Done. {$pushed} notification(s) pushed.");
        return Command::SUCCESS;
    }
}
