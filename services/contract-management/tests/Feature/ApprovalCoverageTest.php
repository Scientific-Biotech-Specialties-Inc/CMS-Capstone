<?php

namespace Tests\Feature;

use App\Models\ApprovalInstance;
use App\Models\ApprovalTask;
use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\ContractApprovalStatus;
use App\Models\ContractCategory;
use App\Models\RoleFallbackRule;
use App\Models\Workflow;
use App\Models\WorkflowStep;
use App\Models\WorkflowStepRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ApprovalCoverageTest extends TestCase
{
    use RefreshDatabase;

    private array $authUser = [];
    private array $holdersByRole = [];

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([\App\Jobs\SyncContractToMeilisearch::class, \App\Jobs\RemoveContractFromMeilisearch::class]);
        config(['services.features.workflow_engine_enabled' => true]);
        config(['services.features.enforce_sod' => true]);
        DB::table('contract_regions')->insertOrIgnore(['region_name' => 'Luzon']);
        ContractApprovalStatus::firstOrCreate(['status_name' => 'Pending']);
        ContractApprovalStatus::firstOrCreate(['status_name' => 'Approved']);
        ContractApprovalStatus::firstOrCreate(['status_name' => 'Rejected']);

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();

            if (str_contains($url, '/internal/verify-token')) {
                return Http::response([
                    'valid' => true,
                    'user' => $this->authUser,
                ], 200);
            }

            if (str_contains($url, '/internal/push')) {
                return Http::response(['success' => true], 201);
            }

            if (str_contains($url, '/describe')) {
                return Http::response([
                    'exists' => true,
                    'deleted' => false,
                    'current_name' => 'Manager',
                    'was_renamed' => false,
                    'name_history' => [],
                ], 200);
            }

            if (str_contains($url, '/users-batch')) {
                return Http::response(['data' => []], 200);
            }

            if (str_contains($url, '/admin/delegations')) {
                return Http::response([
                    'id' => 701,
                    'role_id' => 350,
                    'delegate_user_id' => 66,
                ], 201);
            }

            if (preg_match('#/internal/roles/(\d+)/active-holders#', $url, $m)) {
                $ids = $this->holdersByRole[(int) $m[1]] ?? [];
                $data = array_map(fn ($id) => [
                    'id' => $id,
                    'email' => "user{$id}@sbsi.com",
                    'first_name' => 'User',
                    'last_name' => (string) $id,
                    'department' => 'Operations',
                ], $ids);

                return Http::response([
                    'data' => $data,
                    'empty' => empty($data),
                ], 200);
            }

            return Http::response([], 404);
        });
    }

    private function fakeAuth(int $userId, string $role = 'Admin'): void
    {
        $this->authUser = [
            'id' => $userId,
            'email' => "user{$userId}@sbsi.com",
            'first_name' => 'User',
            'last_name' => (string) $userId,
            'role' => $role,
            'permissions' => ['cms.contracts.view', 'cms.contracts.create', 'cms.contracts.edit', 'cms.contracts.approve'],
            'department' => 'Sales & Marketing',
        ];
    }

    private function fakeHolders(int $roleId, array $userIds): void
    {
        $this->holdersByRole[$roleId] = $userIds;
    }

    private function seedStuckContract(int $roleId = 350, string $taskStatus = 'on_hold', int $creatorId = 10): array
    {
        $category = ContractCategory::create(['category_name' => 'Service Agreement', 'is_active' => true]);
        $pendingStatus = ContractApprovalStatus::where('status_name', 'Pending')->firstOrFail();

        $workflow = Workflow::create([
            'contract_type_id' => $category->category_id,
            'name' => 'Coverage Chain',
            'status' => 'active',
            'resubmit_mode' => 'restart',
        ]);
        $step = WorkflowStep::create(['workflow_id' => $workflow->id, 'order_index' => 1, 'mode' => 'sequential']);
        WorkflowStepRole::create(['step_id' => $step->id, 'auth_role_id' => $roleId, 'role_name_snapshot' => 'Manager']);

        $contract = Contract::create([
            'category_id' => $category->category_id,
            'approval_status_id' => $pendingStatus->approval_status_id,
            'bp_name' => 'Acme Lab',
            'created_by' => $creatorId,
        ]);

        $instance = ApprovalInstance::create([
            'contract_id' => $contract->contract_id,
            'workflow_id' => $workflow->id,
            'run_number' => 1,
            'status' => 'in_progress',
            'current_step_id' => $step->id,
        ]);

        $task = ApprovalTask::create([
            'instance_id' => $instance->id,
            'step_id' => $step->id,
            'auth_role_id' => $roleId,
            'status' => $taskStatus,
        ]);

        return [$contract, $instance, $task];
    }

    public function test_on_hold_task_auto_resumes_when_holder_becomes_available(): void
    {
        [$contract, , $task] = $this->seedStuckContract(350, 'on_hold', 10);
        $this->fakeAuth(99, 'Admin');
        $this->fakeHolders(350, [77]);

        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->getJson("/api/contracts/{$contract->contract_id}/approval-progress")
            ->assertOk();

        $this->assertEquals('pending', $task->fresh()->status);
    }

    public function test_global_role_fallback_routes_empty_role_without_editing_workflow(): void
    {
        $this->fakeAuth(99, 'Admin');
        $this->fakeHolders(350, []);
        $this->fakeHolders(360, [88]);

        // Missing remark is rejected with 422
        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->putJson('/api/workflows/coverage/fallbacks/350', [
                'role_name_snapshot' => 'Manager',
                'fallback_role_id' => 360,
                'fallback_role_name' => 'CEO',
            ])
            ->assertStatus(422);

        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->putJson('/api/workflows/coverage/fallbacks/350', [
                'role_name_snapshot' => 'Manager',
                'fallback_role_id' => 360,
                'fallback_role_name' => 'CEO',
                'reason' => 'No active Manager holder assigned',
            ])
            ->assertOk();

        $fallbackAudit = AuditLog::where('action', 'role_fallback_updated')->first();
        $this->assertNotNull($fallbackAudit);
        $this->assertSame('No active Manager holder assigned', $fallbackAudit->new_data['reason'] ?? null);
        $this->assertSame('Admin', $fallbackAudit->new_data['actor_role'] ?? null);

        $category = ContractCategory::create(['category_name' => 'Supply', 'is_active' => true]);
        $pending = ContractApprovalStatus::where('status_name', 'Pending')->firstOrFail();
        $workflow = Workflow::create(['contract_type_id' => $category->category_id, 'name' => 'Chain', 'status' => 'active', 'resubmit_mode' => 'restart']);
        $step = WorkflowStep::create(['workflow_id' => $workflow->id, 'order_index' => 1, 'mode' => 'sequential']);
        WorkflowStepRole::create(['step_id' => $step->id, 'auth_role_id' => 350, 'role_name_snapshot' => 'Manager']);
        $contract = Contract::create(['category_id' => $category->category_id, 'approval_status_id' => $pending->approval_status_id, 'bp_name' => 'Beta Co', 'created_by' => 10]);

        $instance = app(\App\Services\ApprovalEngineService::class)->startInstance($contract, $workflow->load('steps.workflowStepRoles'));
        $task = $instance->tasks()->firstOrFail();

        $this->assertEquals('pending', $task->status);

        // Fallback role holder (88) can approve directly
        $this->fakeAuth(88, 'CEO');
        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->postJson("/api/contracts/{$contract->contract_id}/approval-tasks/{$task->id}/decision", [
                'decision' => 'approved',
                'comment' => 'Approved via CEO fallback',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        // Removing fallback also requires remark and records audit log
        $this->fakeAuth(99, 'Super Admin');
        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->deleteJson('/api/workflows/coverage/fallbacks/350', [])
            ->assertStatus(422);

        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->deleteJson('/api/workflows/coverage/fallbacks/350', [
                'reason' => 'Primary Manager onboarded',
            ])
            ->assertOk();

        $deleteAudit = AuditLog::where('action', 'role_fallback_deleted')->first();
        $this->assertNotNull($deleteAudit);
        $this->assertSame('Primary Manager onboarded', $deleteAudit->new_data['reason'] ?? null);
        $this->assertSame('Super Admin', $deleteAudit->new_data['actor_role'] ?? null);
        $this->assertSame(360, $deleteAudit->old_data['fallback_role_id'] ?? null);
    }

    public function test_escalate_reassign_and_sod_enforcement(): void
    {
        [$contract, , $task] = $this->seedStuckContract(350, 'pending', 10);
        $this->fakeHolders(350, [55]);

        // Non-owner cannot escalate
        $this->fakeAuth(20, 'Employee');
        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->postJson("/api/contracts/{$contract->contract_id}/approval-tasks/{$task->id}/escalate", [
                'reason' => 'Attempt escalation by another employee.',
            ])
            ->assertStatus(403);

        // Admin cannot escalate
        $this->fakeAuth(99, 'Admin');
        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->postJson("/api/contracts/{$contract->contract_id}/approval-tasks/{$task->id}/escalate", [
                'reason' => 'Attempt escalation by admin user.',
            ])
            ->assertStatus(403);

        // Owner cannot escalate a pending task before 48 hours
        $this->fakeAuth(10, 'Sales');
        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->postJson("/api/contracts/{$contract->contract_id}/approval-tasks/{$task->id}/escalate", [
                'reason' => 'Too early escalation before 48h window.',
            ])
            ->assertStatus(422);

        // After 48 hours, owner can escalate
        $task->created_at = now()->subHours(49);
        $task->save();

        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->postJson("/api/contracts/{$contract->contract_id}/approval-tasks/{$task->id}/escalate", [
                'reason' => 'Manager is on leave with no delegate configured.',
            ])
            ->assertOk();

        $this->assertNotNull($task->fresh()->escalated_at);

        // Super Admin sees escalated task in coverage queue
        $this->fakeAuth(99, 'Super Admin');
        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->getJson('/api/workflows/coverage/stuck-tasks')
            ->assertOk()
            ->assertJsonFragment(['task_id' => $task->id, 'stuck_reason' => 'escalated']);

        // SoD blocks assigning the contract creator
        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->postJson("/api/contracts/{$contract->contract_id}/approval-tasks/{$task->id}/reassign", [
                'user_id' => 10,
                'reason' => 'Attempt self approval',
            ])
            ->assertStatus(422);

        // Super Admin reassigns to backup user 66 with remark
        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->postJson("/api/contracts/{$contract->contract_id}/approval-tasks/{$task->id}/reassign", [
                'user_id' => 66,
                'reason' => 'Manager on emergency leave',
            ])
            ->assertOk()
            ->assertJsonPath('data.assigned_override_user_id', 66);

        $reassignAudit = AuditLog::where('action', 'approval_task_reassigned')->first();
        $this->assertNotNull($reassignAudit);
        $this->assertSame(99, (int) $reassignAudit->user_id);
        $this->assertSame('Super Admin', $reassignAudit->user_role);
        $this->assertSame('Super Admin', $reassignAudit->new_data['actor_role'] ?? null);
        $this->assertSame('Manager on emergency leave', $reassignAudit->new_data['reason'] ?? null);
        $this->assertNull($reassignAudit->old_data['assigned_override_user_id'] ?? null);
        $this->assertSame(66, $reassignAudit->new_data['assigned_override_user_id'] ?? null);

        // Backup user 66 can now approve
        $this->fakeAuth(66, 'Supervisor');
        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->postJson("/api/contracts/{$contract->contract_id}/approval-tasks/{$task->id}/decision", [
                'decision' => 'approved',
                'comment' => 'Approved as assigned backup',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');
    }

    public function test_admin_override_approves_on_hold_task_with_remark(): void
    {
        [$contract, $instance, $task] = $this->seedStuckContract(350, 'on_hold', 10);
        $this->fakeAuth(99, 'Super Admin');
        $this->fakeHolders(350, []);

        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->postJson("/api/contracts/{$contract->contract_id}/approval-tasks/{$task->id}/override", [
                'decision' => 'approved',
                'reason' => 'Emergency executive approval while manager vacant',
            ])
            ->assertOk()
            ->assertJsonPath('data.status', 'approved');

        $this->assertEquals('approved', $instance->fresh()->status);

        $overrideAudit = AuditLog::where('action', 'approval_task_admin_override')->first();
        $this->assertNotNull($overrideAudit);
        $this->assertSame('on_hold', $overrideAudit->old_data['status'] ?? null);
        $this->assertSame('Super Admin', $overrideAudit->new_data['actor_role'] ?? null);
        $this->assertSame('Emergency executive approval while manager vacant', $overrideAudit->new_data['reason'] ?? null);
    }

    public function test_proxy_delegation_creates_cms_audit_log_with_remark(): void
    {
        [$contract, , $task] = $this->seedStuckContract(350, 'on_hold', 10);
        $this->fakeAuth(99, 'Super Admin');
        $this->fakeHolders(350, [66]);

        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->postJson('/api/workflows/coverage/proxy-delegation', [
                'role_id' => 350,
                'delegate_user_id' => 66,
                'start_date' => '2026-12-06',
                'end_date' => '2026-12-13',
                'reason' => 'Granting temporary coverage during leave',
            ])
            ->assertStatus(201);

        $this->assertEquals('pending', $task->fresh()->status);

        $proxyAudit = AuditLog::where('action', 'proxy_delegation_created')->first();
        $this->assertNotNull($proxyAudit);
        $this->assertSame('Super Admin', $proxyAudit->new_data['actor_role'] ?? null);
        $this->assertSame('Granting temporary coverage during leave', $proxyAudit->new_data['reason'] ?? null);
    }

    public function test_on_hold_task_can_be_escalated_immediately_by_owner(): void
    {
        [$contract, , $task] = $this->seedStuckContract(350, 'on_hold', 10);
        $this->fakeAuth(10, 'Employee');

        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->postJson("/api/contracts/{$contract->contract_id}/approval-tasks/{$task->id}/escalate", [
                'reason' => 'No active reviewer exists for this step.',
            ])
            ->assertOk();

        $this->assertNotNull($task->fresh()->escalated_at);
    }

    public function test_expired_non_draft_contract_is_read_only_across_mutations(): void
    {
        [$contract, , $task] = $this->seedStuckContract(350, 'on_hold', 10);
        $contract->update([
            'start_date' => now()->subYear()->toDateString(),
            'end_date'   => now()->subDay()->toDateString(),
        ]);

        $this->assertTrue($contract->fresh()->isExpiredReadOnly());

        // Owner cannot escalate expired contract
        $this->fakeAuth(10, 'Employee');
        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->postJson("/api/contracts/{$contract->contract_id}/approval-tasks/{$task->id}/escalate", [
                'reason' => 'Trying to escalate expired contract.',
            ])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => \App\Models\Contract::EXPIRED_READONLY_MESSAGE]);

        // Admin cannot edit, updateStatus, decide, or create amendment on expired contract
        $this->fakeAuth(99, 'Admin');
        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->putJson("/api/contracts/{$contract->contract_id}", [
                'bp_name' => 'Edited',
            ])
            ->assertStatus(422);

        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->postJson("/api/contracts/{$contract->contract_id}/approval-tasks/{$task->id}/decision", [
                'decision' => 'approved',
            ])
            ->assertStatus(422);

        $this->withHeaders(['Authorization' => 'Bearer tok'])
            ->postJson('/api/contract-amendments', [
                'contract_id' => $contract->contract_id,
                'start_date'  => now()->toDateString(),
                'end_date'    => now()->addMonth()->toDateString(),
            ])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => \App\Models\Contract::EXPIRED_READONLY_MESSAGE]);

        // Draft contracts with past end_date remain editable
        $draftStatus = \App\Models\ContractApprovalStatus::firstOrCreate(['status_name' => 'Draft']);
        $contract->update(['approval_status_id' => $draftStatus->approval_status_id]);
        $this->assertFalse($contract->fresh()->isExpiredReadOnly());
    }
}
