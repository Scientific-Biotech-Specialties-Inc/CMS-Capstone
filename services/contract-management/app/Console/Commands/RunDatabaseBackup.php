<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\BackupSetting;
use App\Models\DatabaseBackup;
use App\Services\DatabaseBackupService;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

final class RunDatabaseBackup extends Command
{
    protected $signature = 'cms:backup {--type=auto : auto|full|differential}';

    protected $description = 'Run scheduled or manual full/differential database backups and prune expired archives.';

    public function handle(DatabaseBackupService $service): int
    {
        $mode = strtolower((string) $this->option('type'));

        if (in_array($mode, ['full', 'differential'], true)) {
            $backup = $service->run($mode, 'manual');
            if ($backup->status !== 'completed') {
                $this->error("Backup failed: {$backup->error_message}");
                return self::FAILURE;
            }
            $this->info("Created {$backup->type} backup: {$backup->file_name} ({$backup->record_count} records)");
            return self::SUCCESS;
        }

        // Auto scheduled mode
        $settings = BackupSetting::current();
        if (!$settings->enabled) {
            $this->line('Automatic backups are disabled.');
            return self::SUCCESS;
        }

        $tz = $settings->timezone ?: 'Asia/Manila';
        $nowLocal = Carbon::now($tz);
        $currentTime = $nowLocal->format('H:i');

        $ranFullToday = false;

        // 1. Check Monthly Full Backup (on full_backup_day, once per calendar month once past full_backup_time)
        if ($nowLocal->day === (int) $settings->full_backup_day && $currentTime >= $settings->full_backup_time) {
            $monthStartUtc = $nowLocal->copy()->startOfMonth()->utc();
            $alreadyRanThisMonth = DatabaseBackup::query()
                ->where('type', 'full')
                ->where('trigger', 'scheduled')
                ->where('status', 'completed')
                ->where('completed_at', '>=', $monthStartUtc)
                ->exists();

            if (!$alreadyRanThisMonth) {
                $backup = $service->run('full', 'scheduled');
                $this->info("Scheduled monthly full backup status: {$backup->status}");
                $ranFullToday = $backup->status === 'completed';
            }
        }

        // 2. Check Daily Differential Backup (once per day once past differential_time, skipping if a full ran today)
        if (!$ranFullToday && $settings->differential_enabled && $currentTime >= $settings->differential_time) {
            $dayStartUtc = $nowLocal->copy()->startOfDay()->utc();
            $alreadyRanToday = DatabaseBackup::query()
                ->whereIn('type', ['full', 'differential'])
                ->where('trigger', 'scheduled')
                ->where('status', 'completed')
                ->where('completed_at', '>=', $dayStartUtc)
                ->exists();

            if (!$alreadyRanToday) {
                $backup = $service->run('differential', 'scheduled');
                $this->info("Scheduled daily differential backup status: {$backup->status}");
            }
        }

        // 3. Prune expired archives beyond retention policy
        $pruned = $service->pruneExpired((int) $settings->retention_days);
        if ($pruned > 0) {
            $this->info("Pruned {$pruned} expired backup archive(s).");
        }

        return self::SUCCESS;
    }
}
