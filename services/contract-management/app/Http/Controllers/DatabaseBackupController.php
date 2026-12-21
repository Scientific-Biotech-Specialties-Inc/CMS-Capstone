<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\BackupSetting;
use App\Models\DatabaseBackup;
use App\Services\AuditLogService;
use App\Services\DatabaseBackupService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

final class DatabaseBackupController extends Controller
{
    public function __construct(
        private readonly DatabaseBackupService $backupService,
        private readonly AuditLogService $auditLogService,
    ) {}

    public function index(): JsonResponse
    {
        $settings = BackupSetting::current();
        $backups = DatabaseBackup::query()
            ->with('baseBackup:id,uuid,file_name,completed_at')
            ->latest('created_at')
            ->limit(50)
            ->get()
            ->map(fn (DatabaseBackup $b) => $this->formatBackup($b))
            ->values();

        $diskName = (string) config('filesystems.default', 'local');

        return response()->json([
            'data' => [
                'settings' => $this->formatSettings($settings),
                'backups' => $backups,
                'storage_disk' => $diskName,
                'storage_label' => str_contains(strtolower($diskName), 'azure')
                    ? 'Microsoft Azure Blob Storage'
                    : (str_contains(strtolower($diskName), 's3') ? 'S3 Object Storage' : 'Local Container Storage'),
            ],
        ]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'full_backup_day' => ['required', 'integer', 'min:1', 'max:28'],
            'full_backup_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'differential_enabled' => ['required', 'boolean'],
            'differential_time' => ['required', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'retention_days' => ['required', 'integer', 'min:7', 'max:3650'],
            'timezone' => ['nullable', 'string', 'max:64'],
        ]);

        $settings = BackupSetting::current();
        $before = $settings->toArray();
        $actorId = $request->get('auth_id') ? (int) $request->get('auth_id') : null;

        $settings->update([
            'enabled' => (bool) $validated['enabled'],
            'full_backup_day' => (int) $validated['full_backup_day'],
            'full_backup_time' => $validated['full_backup_time'],
            'differential_enabled' => (bool) $validated['differential_enabled'],
            'differential_time' => $validated['differential_time'],
            'retention_days' => (int) $validated['retention_days'],
            'timezone' => $validated['timezone'] ?? $settings->timezone ?? 'Asia/Manila',
            'updated_by' => $actorId,
        ]);

        $this->auditLogService->log(
            'backup_settings_updated',
            'BackupSetting',
            (string) $settings->id,
            $actorId,
            $before,
            $settings->fresh()->toArray()
        );

        return response()->json([
            'data' => $this->formatSettings($settings->fresh()),
        ]);
    }

    public function runNow(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:full,differential'],
        ]);

        $actorId = $request->get('auth_id') ? (int) $request->get('auth_id') : null;
        $backup = $this->backupService->run($validated['type'], 'manual', $actorId);
        $backup->load('baseBackup:id,uuid,file_name,completed_at');

        if ($backup->status !== 'completed') {
            return response()->json([
                'message' => $backup->error_message ?: 'Database backup failed.',
                'data' => $this->formatBackup($backup),
            ], 500);
        }

        return response()->json([
            'data' => $this->formatBackup($backup),
        ], 201);
    }

    public function download(int $id)
    {
        $backup = DatabaseBackup::findOrFail($id);
        $diskName = $backup->storage_disk ?: (string) config('filesystems.default', 'local');

        if (!$backup->file_path || !Storage::disk($diskName)->exists($backup->file_path)) {
            return response()->json(['message' => 'Backup archive not found on storage disk.'], 404);
        }

        return Storage::disk($diskName)->download(
            $backup->file_path,
            $backup->file_name ?: "backup-{$backup->id}.json.gz",
            ['Content-Type' => 'application/gzip']
        );
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $backup = DatabaseBackup::findOrFail($id);

        if ($backup->type === 'full' && $backup->differentials()->exists()) {
            return response()->json([
                'message' => 'This full backup is referenced by existing differential backups. Delete its dependent differential backups first.',
            ], 409);
        }

        $actorId = $request->get('auth_id') ? (int) $request->get('auth_id') : null;
        $snapshot = $backup->toArray();
        $this->backupService->deleteBackup($backup);

        $this->auditLogService->log(
            'database_backup_deleted',
            'DatabaseBackup',
            (string) $id,
            $actorId,
            $snapshot,
            []
        );

        return response()->json(['message' => 'Backup archive deleted.']);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatSettings(BackupSetting $s): array
    {
        return [
            'enabled' => (bool) $s->enabled,
            'full_backup_day' => (int) $s->full_backup_day,
            'full_backup_time' => $s->full_backup_time,
            'differential_enabled' => (bool) $s->differential_enabled,
            'differential_time' => $s->differential_time,
            'retention_days' => (int) $s->retention_days,
            'timezone' => $s->timezone ?: 'Asia/Manila',
            'updated_at' => $s->updated_at?->toISOString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function formatBackup(DatabaseBackup $b): array
    {
        return [
            'id' => $b->id,
            'uuid' => $b->uuid,
            'type' => $b->type,
            'trigger' => $b->trigger,
            'status' => $b->status,
            'base_backup_id' => $b->base_backup_id,
            'base_backup_name' => $b->baseBackup?->file_name,
            'storage_disk' => $b->storage_disk,
            'file_name' => $b->file_name,
            'file_size' => (int) $b->file_size,
            'sha256' => $b->sha256,
            'tables_included' => $b->tables_included ?? [],
            'record_count' => (int) $b->record_count,
            'error_message' => $b->error_message,
            'completed_at' => $b->completed_at?->toISOString(),
            'created_at' => $b->created_at?->toISOString(),
        ];
    }
}
