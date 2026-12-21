<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\DatabaseBackup;
use App\Models\Document;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

final readonly class DatabaseBackupService
{
    /**
     * Core relational tables managed by the contract-management service.
     * Each entry is [table_name => timestamp_column_for_differential|null].
     *
     * @var array<string, string|null>
     */
    private const RELATIONAL_TABLES = [
        'contracts' => 'updated_at',
        'contract_amendments' => 'updated_at',
        'contract_version_snapshots' => 'created_at',
        'contract_execution_events' => 'updated_at',
        'contract_approvals' => 'updated_at',
        'approval_workflows' => 'updated_at',
        'approval_workflow_steps' => 'updated_at',
        'contract_approval_instances' => 'updated_at',
        'contract_approval_tasks' => 'updated_at',
        'contract_categories' => null,
        'contract_statuses' => null,
        'contract_approval_statuses' => null,
        'contract_regions' => null,
        'audit_logs' => 'created_at',
    ];

    public function __construct(
        private AuditLogService $auditLogService,
    ) {}

    /**
     * Create a full or differential compressed JSON (.json.gz) database backup.
     * Stores on the configured default Storage disk (local in dev, Azure Blob in production).
     */
    public function run(string $requestedType = 'full', string $trigger = 'manual', ?int $actorId = null): DatabaseBackup
    {
        $type = $requestedType === 'differential' ? 'differential' : 'full';
        $diskName = (string) config('filesystems.default', 'local');
        $uuid = (string) Str::uuid();
        $startedAt = now();

        $baseBackup = null;
        if ($type === 'differential') {
            $baseBackup = DatabaseBackup::query()
                ->where('type', 'full')
                ->where('status', 'completed')
                ->latest('completed_at')
                ->first();

            // A differential backup requires an existing full base; auto-promote to full if none exists yet.
            if (!$baseBackup) {
                $type = 'full';
            }
        }

        try {
            $since = $type === 'differential' ? $baseBackup?->completed_at : null;
            [$tablesPayload, $tablesIncluded, $totalRecords] = $this->collectData($type, $since);

            $manifest = [
                'format_version' => '1.0',
                'service' => 'contract-management',
                'backup_uuid' => $uuid,
                'type' => $type,
                'trigger' => $trigger,
                'base_backup_uuid' => $baseBackup?->uuid,
                'since_utc' => $since?->toISOString(),
                'generated_at_utc' => $startedAt->toISOString(),
                'storage_disk' => $diskName,
                'record_count' => $totalRecords,
                'tables' => $tablesPayload,
            ];

            $json = json_encode($manifest, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                throw new \RuntimeException('Failed to encode backup payload to JSON.');
            }

            $compressed = gzencode($json, 6);
            if ($compressed === false) {
                throw new \RuntimeException('Failed to gzip-compress backup archive.');
            }

            $sha256 = hash('sha256', $compressed);
            $stamp = $startedAt->format('Ymd_His');
            $fileName = "cms_{$type}_backup_{$stamp}.json.gz";
            $filePath = "backups/database/{$type}/{$fileName}";

            $written = Storage::disk($diskName)->put($filePath, $compressed);
            if (!$written) {
                throw new \RuntimeException("Unable to write backup archive to storage disk [{$diskName}].");
            }

            $backup = DatabaseBackup::create([
                'uuid' => $uuid,
                'type' => $type,
                'trigger' => $trigger,
                'status' => 'completed',
                'base_backup_id' => $baseBackup?->id,
                'storage_disk' => $diskName,
                'file_path' => $filePath,
                'file_name' => $fileName,
                'file_size' => strlen($compressed),
                'sha256' => $sha256,
                'tables_included' => $tablesIncluded,
                'record_count' => $totalRecords,
                'created_by' => $actorId,
                'completed_at' => now(),
            ]);

            $this->auditLogService->log(
                'database_backup_created',
                'DatabaseBackup',
                (string) $backup->id,
                $actorId,
                [],
                [
                    'uuid' => $backup->uuid,
                    'type' => $backup->type,
                    'trigger' => $backup->trigger,
                    'file_name' => $backup->file_name,
                    'file_size' => $backup->file_size,
                    'record_count' => $backup->record_count,
                    'storage_disk' => $backup->storage_disk,
                    'sha256' => $backup->sha256,
                ]
            );

            return $backup;
        } catch (Throwable $e) {
            report($e);

            return DatabaseBackup::create([
                'uuid' => $uuid,
                'type' => $type,
                'trigger' => $trigger,
                'status' => 'failed',
                'base_backup_id' => $baseBackup?->id,
                'storage_disk' => $diskName,
                'error_message' => mb_substr($e->getMessage(), 0, 1000),
                'created_by' => $actorId,
                'completed_at' => now(),
            ]);
        }
    }

    /**
     * Delete expired backups older than $retentionDays while preserving any full backup
     * that is still the active base for non-expired differential backups.
     */
    public function pruneExpired(int $retentionDays): int
    {
        $cutoff = now()->subDays(max(1, $retentionDays));
        $expired = DatabaseBackup::query()
            ->where('created_at', '<', $cutoff)
            ->orderBy('created_at')
            ->get();

        $deletedCount = 0;
        foreach ($expired as $backup) {
            if ($backup->type === 'full') {
                $hasActiveChildren = DatabaseBackup::query()
                    ->where('base_backup_id', $backup->id)
                    ->where('created_at', '>=', $cutoff)
                    ->exists();
                if ($hasActiveChildren) {
                    continue;
                }
            }

            $this->deleteBackup($backup);
            $deletedCount++;
        }

        return $deletedCount;
    }

    /**
     * Delete a backup archive from storage and remove its database record.
     */
    public function deleteBackup(DatabaseBackup $backup): void
    {
        if ($backup->file_path) {
            try {
                $disk = Storage::disk($backup->storage_disk ?: config('filesystems.default', 'local'));
                if ($disk->exists($backup->file_path)) {
                    $disk->delete($backup->file_path);
                }
            } catch (Throwable $e) {
                report($e);
            }
        }

        $backup->delete();
    }

    /**
     * @return array{0: array<string, array<int, mixed>>, 1: array<int, string>, 2: int}
     */
    private function collectData(string $type, ?Carbon $since): array
    {
        $tablesPayload = [];
        $tablesIncluded = [];
        $totalRecords = 0;

        foreach (self::RELATIONAL_TABLES as $table => $timestampColumn) {
            if (!Schema::hasTable($table)) {
                continue;
            }

            $query = DB::table($table);
            if ($type === 'differential' && $since !== null) {
                if ($timestampColumn !== null && Schema::hasColumn($table, $timestampColumn)) {
                    $query->where($timestampColumn, '>=', $since);
                } elseif (Schema::hasColumn($table, 'created_at')) {
                    $query->where('created_at', '>=', $since);
                } else {
                    // Static lookup tables without timestamps are already captured in the base full backup.
                    continue;
                }
            }

            $rows = $query->get()->map(fn ($row) => (array) $row)->all();
            $tablesPayload[$table] = $rows;
            $tablesIncluded[] = $table;
            $totalRecords += count($rows);
        }

        // Also capture document metadata (MongoDB in production, SQLite documents table in tests)
        try {
            $docQuery = Document::query();
            if ($type === 'differential' && $since !== null) {
                $docQuery->where('uploaded_at', '>=', $since);
            }
            $docs = $docQuery->get()->map(fn (Document $doc) => $doc->toArray())->all();
            $tablesPayload['documents'] = $docs;
            $tablesIncluded[] = 'documents';
            $totalRecords += count($docs);
        } catch (Throwable $e) {
            // Do not fail relational backup if MongoDB is temporarily unreachable
            report($e);
        }

        return [$tablesPayload, $tablesIncluded, $totalRecords];
    }
}
