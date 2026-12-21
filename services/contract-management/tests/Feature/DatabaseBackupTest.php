<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\ContractApprovalStatus;
use App\Models\DatabaseBackup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

final class DatabaseBackupTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake(config('filesystems.default', 'local'));
        Http::fake([
            '*/internal/verify-token' => function ($request) {
                $role = $request['token'] === 'admin' ? 'Admin' : 'Sales';
                return Http::response([
                    'valid' => true,
                    'user' => [
                        'id' => $role === 'Admin' ? 1 : 2,
                        'name' => $role === 'Admin' ? 'System Admin' : 'Sales User',
                        'role' => $role,
                        'permissions' => ['cms.contracts.view'],
                    ],
                ]);
            },
        ]);
    }

    public function test_non_admin_cannot_access_backup_endpoints(): void
    {
        $this->withToken('sales')
            ->getJson('/api/admin/backups')
            ->assertStatus(403);
    }

    public function test_admin_can_configure_and_run_full_and_differential_backups(): void
    {
        $approvedId = ContractApprovalStatus::firstOrCreate(['status_name' => 'Approved'])->approval_status_id;

        Contract::create([
            'contract_code' => 'CTR-BKP-001',
            'bp_name' => 'Initial Partner',
            'approval_status_id' => $approvedId,
            'created_by' => 1,
            'end_date' => now()->addYear(),
        ]);

        // Update backup schedule settings
        $this->withToken('admin')
            ->putJson('/api/admin/backups/settings', [
                'enabled' => true,
                'full_backup_day' => 1,
                'full_backup_time' => '02:00',
                'differential_enabled' => true,
                'differential_time' => '03:00',
                'retention_days' => 90,
                'timezone' => 'Asia/Manila',
            ])
            ->assertOk()
            ->assertJsonPath('data.full_backup_day', 1)
            ->assertJsonPath('data.retention_days', 90);

        // Run Full Backup
        $fullRes = $this->withToken('admin')
            ->postJson('/api/admin/backups/run', ['type' => 'full'])
            ->assertStatus(201)
            ->assertJsonPath('data.type', 'full')
            ->assertJsonPath('data.status', 'completed');

        $fullId = $fullRes->json('data.id');
        $fullBackup = DatabaseBackup::findOrFail($fullId);
        $this->assertNotEmpty($fullBackup->sha256);
        Storage::disk($fullBackup->storage_disk)->assertExists($fullBackup->file_path);

        // Download Full Backup archive
        $this->withToken('admin')
            ->get("/api/admin/backups/{$fullId}/download")
            ->assertOk();

        // Add a new contract after full backup, then run Differential Backup
        $this->travel(5)->seconds();
        Contract::create([
            'contract_code' => 'CTR-BKP-002',
            'bp_name' => 'Delta Partner',
            'approval_status_id' => $approvedId,
            'created_by' => 1,
            'end_date' => now()->addYear(),
        ]);

        $diffRes = $this->withToken('admin')
            ->postJson('/api/admin/backups/run', ['type' => 'differential'])
            ->assertStatus(201)
            ->assertJsonPath('data.type', 'differential')
            ->assertJsonPath('data.base_backup_id', $fullId);

        // Deleting base full backup while differential exists is blocked with 409
        $this->withToken('admin')
            ->deleteJson("/api/admin/backups/{$fullId}")
            ->assertStatus(409);

        // Deleting differential first succeeds, then deleting full succeeds
        $diffId = $diffRes->json('data.id');
        $this->withToken('admin')->deleteJson("/api/admin/backups/{$diffId}")->assertOk();
        $this->withToken('admin')->deleteJson("/api/admin/backups/{$fullId}")->assertOk();
    }
}
