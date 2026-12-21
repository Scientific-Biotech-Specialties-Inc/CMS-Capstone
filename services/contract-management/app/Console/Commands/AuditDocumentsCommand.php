<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Document;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

final class AuditDocumentsCommand extends Command
{
    protected $signature = 'documents:audit
        {--fix : Mark missing-file records (file_status=missing) and prune stale unattached uploads}
        {--hours=24 : Age threshold in hours before an unattached document is treated as stale}';

    protected $description = 'Audit document metadata against persistent storage for missing files and stale unattached uploads.';

    public function handle(): int
    {
        $disk = config('filesystems.default', 'local');
        $fix = (bool) $this->option('fix');
        $hours = max(0, (int) $this->option('hours'));
        $cutoff = now()->subHours($hours);

        $scanned = 0;
        $missingCount = 0;
        $staleOrphanCount = 0;
        $prunedCount = 0;
        $referencedPaths = [];

        foreach (Document::cursor() as $doc) {
            $scanned++;
            if ($doc->file_path) {
                $referencedPaths[$doc->file_path] = true;
            }

            $exists = $doc->hasFileOnDisk($disk);
            if (!$exists) {
                $missingCount++;
                $this->warn("MISSING: id={$doc->getKey()} contract={$doc->contract_id} name={$doc->file_name}");
                if ($fix && $doc->file_status !== 'missing') {
                    $doc->update(['file_status' => 'missing']);
                }
            } elseif ($fix && $doc->file_status === 'missing') {
                $doc->update(['file_status' => null]);
            }

            $isStaleUnattached = $doc->contract_id === null
                && ($doc->uploaded_at === null || $doc->uploaded_at->lte($cutoff));
            if ($isStaleUnattached) {
                $staleOrphanCount++;
                $this->warn("ORPHAN: id={$doc->getKey()} name={$doc->file_name} uploaded_at={$doc->uploaded_at}");
                if ($fix) {
                    if ($exists && $doc->file_path) {
                        Storage::disk($disk)->delete($doc->file_path);
                    }
                    $doc->delete();
                    $prunedCount++;
                }
            }
        }

        $untracked = 0;
        if (Storage::disk($disk)->exists('contracts')) {
            foreach (Storage::disk($disk)->allFiles('contracts') as $path) {
                if (!isset($referencedPaths[$path])) {
                    $untracked++;
                }
            }
        }

        $this->info(sprintf(
            'Audit complete: scanned=%d missing_files=%d stale_orphans=%d pruned=%d untracked_files=%d',
            $scanned,
            $missingCount,
            $staleOrphanCount,
            $prunedCount,
            $untracked
        ));

        return Command::SUCCESS;
    }
}
