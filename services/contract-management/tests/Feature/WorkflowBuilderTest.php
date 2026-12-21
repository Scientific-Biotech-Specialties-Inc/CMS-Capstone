<?php

namespace Tests\Feature;

use App\Models\ApprovalInstance;
use App\Models\ApprovalTask;
use App\Models\AuditLog;
use App\Models\Contract;
use App\Models\ContractApprovalStatus;
use App\Models\ContractCategory;
use App\Models\Workflow;
use App\Models\WorkflowStep;
use App\Models\WorkflowStepRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Phase 4 of the dynamic approval workflow engine plan: Workflow Builder
 * admin endpoints. Admin-only (role:Admin middleware), proxies role data
 * from auth-module, enforces decision #6 (role must hold
 * cms.contracts.view + edit to be activatable) and decision #9 (one
 * active workflow per contract type).
 */
class WorkflowBuilderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Bus::fake([\App\Jobs\SyncContractToMeilisearch::class, \App\Jobs\RemoveContractFromMeilisearch::class]);
        DB::table('contract_regions')->insertOrIgnore(['region_name' => 'Luzon']);
        ContractApprovalStatus::firstOrCreate(['status_name' => 'Pending']);
        ContractApprovalStatus::firstOrCreate(['status_name' => 'Approved']);
    }

    private function fakeAdminAuth(string $role = 'Admin', bool $passwordValid = true, string $department = 'IT'): void
    {
        Http::fake([
            'http://auth-service:8000/api/internal/verify-token' => Http::response([
                'valid' => true,
                'user' => [
                    'id' => 1,
                    'email' => 'admin@sbsi.com',
                    'first_name' => 'Admin',
                    'last_name' => 'User',
                    'role' => $role,
                    'permissions' => ['cms.contracts.view', 'cms.contracts.edit'],
                    'department' => $department,
                ],
            ], 200),
            'http://auth-service:8000/api/verify-password' => $passwordValid
                ? Http::response(['valid' => true, 'message' => 'Password verified.'], 200)
                : Http::response(['valid' => false, 'message' => 'Invalid password.'], 400),
            'http://auth-service:8000/api/internal/roles/*/active-holders' => Http::response([
                'data' => [['id' => 77, 'email' => 'mgr@sbsi.com', 'first_name' => 'Mgr', 'last_name' => 'One', 'department' => 'Operations']],
                'empty' => false,
            ], 200),
            'http://notification:8000/api/internal/push' => Http::response(['success' => true], 201),
        ]);
    }

    private function fakeRolePermissions(array $roleIdToSlugs, string $department = 'IT', bool $passwordValid = true): void
    {
        $allPerms = [
            ['id' => 1, 'slug' => 'cms.contracts.view'],
            ['id' => 2, 'slug' => 'cms.contracts.edit'],
            ['id' => 3, 'slug' => 'cms.contracts.approve'],
            ['id' => 4, 'slug' => 'cms.contracts.delete'],
        ];
        $slugToId = collect($allPerms)->mapWithKeys(fn ($p) => [$p['slug'] => $p['id']])->all();

        Http::fake(array_merge(
            [
                'http://auth-service:8000/api/internal/verify-token' => Http::response([
                    'valid' => true,
                    'user' => [
                        'id' => 1, 'email' => 'admin@sbsi.com', 'first_name' => 'Admin', 'last_name' => 'User',
                        'role' => 'Admin', 'permissions' => ['cms.contracts.view', 'cms.contracts.edit'],
                        'department' => $department,
                    ],
                ], 200),
                'http://auth-service:8000/api/verify-password' => fn (\Illuminate\Http\Client\Request $request) =>
                    ($request['password'] ?? '') === 'wrong-pass'
                        ? Http::response(['valid' => false, 'message' => 'Invalid password.'], 400)
                        : Http::response(['valid' => true, 'message' => 'Password verified.'], 200),
                'http://auth-service:8000/api/admin/permissions*' => Http::response($allPerms, 200),
                'http://auth-service:8000/api/internal/roles/*/describe' => Http::response([
                    'exists' => true, 'deleted' => false, 'current_name' => 'Manager',
                ]),
                'http://auth-service:8000/api/internal/roles/*/active-holders' => Http::response([
                    'data' => [['id' => 77, 'email' => 'mgr@sbsi.com', 'first_name' => 'Mgr', 'last_name' => 'One', 'department' => 'Operations']],
                    'empty' => false,
                ], 200),
                'http://notification:8000/api/internal/push' => Http::response(['success' => true], 201),
            ],
            collect($roleIdToSlugs)->mapWithKeys(function ($slugs, $roleId) use ($slugToId) {
                $ids = array_map(fn ($slug) => $slugToId[$slug], $slugs);
                return ["http://auth-service:8000/api/admin/roles/{$roleId}/permissions" => Http::response($ids, 200)];
            })->all()
        ));
    }

    private function makeCategory(string $name = 'Service Agreement'): ContractCategory
    {
        return ContractCategory::create(['category_name' => $name, 'is_active' => true]);
    }

    // ── Listing ─────────────────────────────────────────────────────────

    public function test_contract_types_list_shows_active_and_draft_workflow_summaries()
    {
        $this->fakeAdminAuth();
        $category = $this->makeCategory();
        Workflow::create(['contract_type_id' => $category->category_id, 'name' => 'Live', 'status' => 'active']);
        Workflow::create(['contract_type_id' => $category->category_id, 'name' => 'Draft attempt', 'status' => 'draft']);

        $response = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->getJson('/api/workflows/contract-types');

        $response->assertOk();
        $data = $response->json('data');
        $entry = collect($data)->firstWhere('contract_type_id', $category->category_id);
        $this->assertNotNull($entry['active_workflow']);
        $this->assertEquals('Live', $entry['active_workflow']['name']);
        $this->assertNotNull($entry['draft_workflow']);
        $this->assertEquals('Draft attempt', $entry['draft_workflow']['name']);
    }

    public function test_non_admin_cannot_access_workflow_builder()
    {
        Http::fake([
            'http://auth-service:8000/api/internal/verify-token' => Http::response([
                'valid' => true,
                'user' => ['id' => 2, 'role' => 'Manager', 'permissions' => ['cms.contracts.view'], 'department' => 'Operations'],
            ], 200),
        ]);

        $response = $this->withHeaders(['Authorization' => 'Bearer manager-token'])
            ->getJson('/api/workflows/contract-types');

        $response->assertStatus(403);
    }

    // ── Save validation (decision #6) ──────────────────────────────────

    public function test_draft_can_be_saved_with_zero_steps()
    {
        $this->fakeAdminAuth();
        $category = $this->makeCategory();

        $response = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->postJson('/api/workflows', [
                'contract_type_id' => $category->category_id,
                'name' => 'Empty draft',
                'status' => 'draft',
                'steps' => [],
            ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('workflows', ['name' => 'Empty draft', 'status' => 'draft']);
    }

    public function test_activating_a_workflow_with_no_steps_is_rejected()
    {
        $this->fakeAdminAuth();
        $category = $this->makeCategory();

        $response = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->postJson('/api/workflows', [
                'contract_type_id' => $category->category_id,
                'name' => 'Empty active attempt',
                'status' => 'active',
                'steps' => [],
            ]);

        $response->assertStatus(422);
        $this->assertDatabaseMissing('workflows', ['name' => 'Empty active attempt']);
    }

    public function test_activating_with_a_role_missing_required_permissions_is_rejected()
    {
        $this->fakeAdminAuth();
        $this->fakeRolePermissions([350 => ['cms.contracts.approve']]); // missing view+edit
        $category = $this->makeCategory();

        $response = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->postJson('/api/workflows', [
                'contract_type_id' => $category->category_id,
                'name' => 'Underpermissioned chain',
                'status' => 'active',
                'steps' => [
                    ['order_index' => 1, 'mode' => 'sequential', 'roles' => [
                        ['auth_role_id' => 350, 'role_name' => 'Manager'],
                    ]],
                ],
            ]);

        $response->assertStatus(422);
        $this->assertDatabaseMissing('workflows', ['name' => 'Underpermissioned chain']);
    }

    public function test_activating_with_a_fully_permissioned_role_succeeds()
    {
        $this->fakeAdminAuth();
        $this->fakeRolePermissions([350 => ['cms.contracts.view', 'cms.contracts.edit', 'cms.contracts.approve']]);
        $category = $this->makeCategory();

        $response = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->postJson('/api/workflows', [
                'contract_type_id' => $category->category_id,
                'name' => 'Fully permissioned chain',
                'status' => 'active',
                'steps' => [
                    ['order_index' => 1, 'mode' => 'sequential', 'roles' => [
                        ['auth_role_id' => 350, 'role_name' => 'Manager'],
                    ]],
                ],
            ]);

        $response->assertStatus(201);
        $this->assertDatabaseHas('workflows', ['name' => 'Fully permissioned chain', 'status' => 'active']);
        $this->assertDatabaseHas('workflow_step_roles', ['auth_role_id' => 350, 'role_name_snapshot' => 'Manager']);
    }

    public function test_parallel_step_requires_all_assigned_roles_to_pass_validation()
    {
        $this->fakeAdminAuth();
        $this->fakeRolePermissions([
            350 => ['cms.contracts.view', 'cms.contracts.edit'],
            351 => ['cms.contracts.view'], // missing edit
        ]);
        $category = $this->makeCategory();

        $response = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->postJson('/api/workflows', [
                'contract_type_id' => $category->category_id,
                'name' => 'Parallel chain',
                'status' => 'active',
                'steps' => [
                    ['order_index' => 1, 'mode' => 'parallel', 'roles' => [
                        ['auth_role_id' => 350, 'role_name' => 'Sales'],
                        ['auth_role_id' => 351, 'role_name' => 'Finance'],
                    ]],
                ],
            ]);

        $response->assertStatus(422);
    }

    // ── Single active workflow per contract type (decision #9) ────────

    public function test_cannot_activate_a_second_workflow_for_the_same_contract_type()
    {
        $this->fakeAdminAuth();
        $this->fakeRolePermissions([350 => ['cms.contracts.view', 'cms.contracts.edit']]);
        $category = $this->makeCategory();

        Workflow::create(['contract_type_id' => $category->category_id, 'name' => 'Existing live chain', 'status' => 'active']);

        $response = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->postJson('/api/workflows', [
                'contract_type_id' => $category->category_id,
                'name' => 'Second active attempt',
                'status' => 'active',
                'steps' => [
                    ['order_index' => 1, 'mode' => 'sequential', 'roles' => [
                        ['auth_role_id' => 350, 'role_name' => 'Manager'],
                    ]],
                ],
            ]);

        $response->assertStatus(422);
        $this->assertDatabaseMissing('workflows', ['name' => 'Second active attempt']);
    }

    public function test_updating_an_already_active_workflow_does_not_conflict_with_itself()
    {
        $this->fakeAdminAuth();
        $this->fakeRolePermissions([350 => ['cms.contracts.view', 'cms.contracts.edit']]);
        $category = $this->makeCategory();

        $workflow = Workflow::create(['contract_type_id' => $category->category_id, 'name' => 'Live chain', 'status' => 'active']);

        $response = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->putJson("/api/workflows/{$workflow->id}", [
                'contract_type_id' => $category->category_id,
                'name' => 'Live chain renamed',
                'status' => 'active',
                'edit_remark' => 'Renaming live approval chain for clarity',
                'steps' => [
                    ['order_index' => 1, 'mode' => 'sequential', 'roles' => [
                        ['auth_role_id' => 350, 'role_name' => 'Manager'],
                    ]],
                ],
            ]);

        $response->assertOk();
        $this->assertDatabaseHas('workflows', ['id' => $workflow->id, 'name' => 'Live chain renamed', 'status' => 'active']);
    }

    public function test_updating_a_workflow_fully_replaces_its_steps()
    {
        $this->fakeAdminAuth();
        $this->fakeRolePermissions([350 => ['cms.contracts.view', 'cms.contracts.edit']]);
        $category = $this->makeCategory();

        $workflow = Workflow::create(['contract_type_id' => $category->category_id, 'name' => 'Chain', 'status' => 'draft']);
        $oldStep = WorkflowStep::create(['workflow_id' => $workflow->id, 'order_index' => 1, 'mode' => 'sequential']);
        WorkflowStepRole::create(['step_id' => $oldStep->id, 'auth_role_id' => 999, 'role_name_snapshot' => 'Old Role']);

        $response = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->putJson("/api/workflows/{$workflow->id}", [
                'contract_type_id' => $category->category_id,
                'name' => 'Chain',
                'status' => 'draft',
                'edit_remark' => 'Updated draft step role',
                'steps' => [
                    ['order_index' => 1, 'mode' => 'sequential', 'roles' => [
                        ['auth_role_id' => 350, 'role_name' => 'New Role'],
                    ]],
                ],
            ]);

        $response->assertOk();
        $this->assertDatabaseMissing('workflow_step_roles', ['auth_role_id' => 999]);
        $this->assertDatabaseHas('workflow_step_roles', ['auth_role_id' => 350, 'role_name_snapshot' => 'New Role']);
        $this->assertDatabaseCount('workflow_steps', 1);
    }

    // ── Duplication (decision #10) ─────────────────────────────────────

    public function test_duplicate_workflow_copies_steps_to_a_new_draft_without_linking_back()
    {
        $this->fakeAdminAuth();
        $sourceCategory = $this->makeCategory('Service Agreement');
        $targetCategory = $this->makeCategory('Supply Contract');

        $source = Workflow::create(['contract_type_id' => $sourceCategory->category_id, 'name' => 'Source chain', 'status' => 'active']);
        $step = WorkflowStep::create(['workflow_id' => $source->id, 'order_index' => 1, 'mode' => 'sequential']);
        WorkflowStepRole::create(['step_id' => $step->id, 'auth_role_id' => 350, 'role_name_snapshot' => 'Manager']);

        $response = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->postJson("/api/workflows/{$source->id}/duplicate", [
                'target_contract_type_id' => $targetCategory->category_id,
                'name' => 'Copied chain',
            ]);

        $response->assertStatus(201);
        $copyId = $response->json('data.id');

        $this->assertNotEquals($source->id, $copyId);
        $this->assertDatabaseHas('workflows', ['id' => $copyId, 'name' => 'Copied chain', 'status' => 'draft', 'contract_type_id' => $targetCategory->category_id]);
        $this->assertDatabaseCount('workflow_steps', 2); // original + copy
        $this->assertDatabaseCount('workflow_step_roles', 2);

        // Editing the copy's steps must not affect the source.
        WorkflowStep::where('workflow_id', $copyId)->delete();
        $this->assertDatabaseCount('workflow_steps', 1);
        $this->assertEquals($step->id, WorkflowStep::first()->id);
    }

    // ── Deletion guard ──────────────────────────────────────────────────

    public function test_cannot_delete_a_workflow_that_has_been_used_by_a_contract()
    {
        $this->fakeAdminAuth();
        $category = $this->makeCategory();
        $workflow = Workflow::create(['contract_type_id' => $category->category_id, 'name' => 'Used chain', 'status' => 'active']);

        $contract = Contract::create([
            'category_id' => $category->category_id,
            'approval_status_id' => ContractApprovalStatus::where('status_name', 'Pending')->first()->approval_status_id,
            'bp_name' => 'Vendor', 'item_code' => 'ITM-1', 'description' => 'd',
            'serial_number' => 'SN-1', 'sbu_number' => 'SBU-1',
            'region_id' => DB::table('contract_regions')->first()->region_id,
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'created_by' => 1,
        ]);

        ApprovalInstance::create([
            'contract_id' => $contract->contract_id,
            'workflow_id' => $workflow->id,
            'run_number' => 1,
            'status' => 'in_progress',
        ]);

        $response = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->deleteJson("/api/workflows/{$workflow->id}", [
                'reason' => 'Attempting cleanup of obsolete workflow',
            ]);

        $response->assertStatus(409);
        $this->assertDatabaseHas('workflows', ['id' => $workflow->id]);
    }

    public function test_can_delete_an_unused_draft_workflow()
    {
        $this->fakeAdminAuth();
        $category = $this->makeCategory();
        $workflow = Workflow::create(['contract_type_id' => $category->category_id, 'name' => 'Unused draft', 'status' => 'draft']);

        $response = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->deleteJson("/api/workflows/{$workflow->id}", [
                'reason' => 'Draft no longer needed by operations',
            ]);

        $response->assertOk();
        $this->assertDatabaseMissing('workflows', ['id' => $workflow->id]);
    }

    // ── Step-replacement guard (run immutability) ────────────────────────
    // Replacing steps cascade-deletes tasks and orphans live runs — blocked
    // with 409 when any approval run references the workflow. Duplicate
    // the workflow to evolve the chain instead.

    private function makeUsedWorkflow(): array
    {
        $category = $this->makeCategory();
        $workflow = Workflow::create(['contract_type_id' => $category->category_id, 'name' => 'Live chain', 'status' => 'active']);
        $step = WorkflowStep::create(['workflow_id' => $workflow->id, 'order_index' => 1, 'mode' => 'sequential']);
        WorkflowStepRole::create(['step_id' => $step->id, 'auth_role_id' => 350, 'role_name_snapshot' => 'Manager']);

        $contract = Contract::create([
            'category_id' => $category->category_id,
            'approval_status_id' => ContractApprovalStatus::where('status_name', 'Pending')->first()->approval_status_id,
            'bp_name' => 'Vendor', 'item_code' => 'ITM-1', 'description' => 'd',
            'serial_number' => 'SN-1', 'sbu_number' => 'SBU-1',
            'region_id' => DB::table('contract_regions')->first()->region_id,
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'created_by' => 1,
        ]);

        ApprovalInstance::create([
            'contract_id' => $contract->contract_id,
            'workflow_id' => $workflow->id,
            'run_number' => 1,
            'status' => 'in_progress',
        ]);

        return [$category, $workflow, $step];
    }

    public function test_cannot_replace_steps_of_workflow_with_live_runs()
    {
        $this->fakeAdminAuth();
        [$category, $workflow, $step] = $this->makeUsedWorkflow();

        $response = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->putJson("/api/workflows/{$workflow->id}", [
                'contract_type_id' => $category->category_id,
                'name' => 'Live chain',
                'status' => 'draft',
                'edit_remark' => 'Attempting direct edit on used chain',
                'password' => 'Secret123!',
                'steps' => [
                    ['order_index' => 1, 'mode' => 'sequential', 'roles' => [
                        ['auth_role_id' => 350, 'role_name' => 'Manager'],
                    ]],
                    ['order_index' => 2, 'mode' => 'sequential', 'roles' => [
                        ['auth_role_id' => 351, 'role_name' => 'CEO'],
                    ]],
                ],
            ]);

        $response->assertStatus(409);
        // Original step row untouched — live task references intact.
        $this->assertDatabaseHas('workflow_steps', ['id' => $step->id]);
        $this->assertDatabaseCount('workflow_steps', 1);
    }

    public function test_metadata_only_save_allowed_on_workflow_with_runs()
    {
        $this->fakeAdminAuth();
        [$category, $workflow, $step] = $this->makeUsedWorkflow();

        $response = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->putJson("/api/workflows/{$workflow->id}", [
                'contract_type_id' => $category->category_id,
                'name' => 'Live chain (renamed)',
                'status' => 'draft',
                'resubmit_mode' => 'restart',
                'edit_remark' => 'Renamed chain label without altering steps',
                'password' => 'Secret123!',
                'steps' => [
                    ['order_index' => 1, 'mode' => 'sequential', 'roles' => [
                        ['auth_role_id' => 350, 'role_name' => 'Manager'],
                    ]],
                ],
            ]);

        $response->assertOk();
        $this->assertDatabaseHas('workflows', ['id' => $workflow->id, 'name' => 'Live chain (renamed)']);
        $this->assertDatabaseHas('workflow_steps', ['id' => $step->id]);
    }

    public function test_admin_can_add_a_new_contract_type_and_duplicate_is_rejected()
    {
        $this->fakeAdminAuth();

        $create = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->postJson('/api/workflows/contract-types', [
                'category_name' => '  Field Service  ',
            ]);

        $create->assertStatus(201)
            ->assertJsonPath('data.contract_type_name', 'Field Service')
            ->assertJsonPath('data.is_active', true);

        $this->assertDatabaseHas('contract_categories', ['category_name' => 'Field Service']);

        $duplicate = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->postJson('/api/workflows/contract-types', [
                'category_name' => 'Field Service',
            ]);

        $duplicate->assertStatus(422)
            ->assertJsonValidationErrors(['category_name']);
    }

    public function test_activating_a_reviewer_change_preserves_an_ongoing_contract_workflow(): void
    {
        $this->fakeRolePermissions([350 => ['cms.contracts.view', 'cms.contracts.edit']]);
        [$category, $oldVersion, $oldStep] = $this->makeUsedWorkflow();
        $client = $this->withToken('admin-token');
        $client->getJson("/api/workflows/{$oldVersion->id}")->assertOk()->assertJsonPath('data.has_runs', true);

        $role = ['auth_role_id' => 350, 'role_name' => 'Manager'];
        $payload = [
            'contract_type_id' => $category->category_id,
            'name' => 'Updated execution reviewers',
            'steps' => [['order_index' => 1, 'mode' => 'sequential', 'roles' => [$role]]],
            'execution_reviewers' => ['Client Review' => [$role]],
        ];

        $draftId = $client->postJson('/api/workflows', $payload + ['status' => 'draft'])->assertCreated()->json('data.id');
        $client->getJson('/api/workflows/contract-types')->assertOk()
            ->assertJsonPath('data.0.active_workflow.id', $oldVersion->id)
            ->assertJsonPath('data.0.draft_workflow.id', $draftId);

        $replacement = [
            'status' => 'active',
            'replace_active_workflow_id' => $oldVersion->id,
            'edit_remark' => 'Added client review execution reviewer',
            'password' => 'Secret123!',
            'restart_scope' => 'none',
        ];
        $client->putJson("/api/workflows/{$draftId}", $payload + $replacement)->assertOk()
            ->assertJsonPath('data.execution_reviewers.Client Review.0.auth_role_id', 350);
        $client->getJson('/api/workflows/contract-types')->assertOk()
            ->assertJsonPath('data.0.active_workflow.id', $draftId)
            ->assertJsonPath('data.0.draft_workflow', null);

        $this->assertNotNull($oldVersion->refresh()->superseded_at);
        $this->assertNull($oldVersion->execution_reviewers);
        $this->assertDatabaseHas('workflow_steps', ['id' => $oldStep->id]);
        $this->assertDatabaseHas('approval_instances', ['workflow_id' => $oldVersion->id, 'status' => 'in_progress']);
        $this->assertEquals($draftId, app(\App\Services\ApprovalEngineService::class)->resolveActiveWorkflow($category->category_id)?->id);

        $client->postJson('/api/workflows', $payload + $replacement)->assertConflict();
        $this->assertDatabaseHas('workflows', ['id' => $draftId, 'status' => 'active']);
    }

    public function test_activating_a_new_version_of_a_used_draft_hides_the_old_draft(): void
    {
        $this->fakeRolePermissions([350 => ['cms.contracts.view', 'cms.contracts.edit']]);
        [$category, $draft] = $this->makeUsedWorkflow();
        $draft->update(['status' => 'draft']);

        $client = $this->withToken('admin-token');
        $newId = $client->postJson('/api/workflows', [
            'contract_type_id' => $category->category_id,
            'name' => 'Reactivated version',
            'status' => 'active',
            'replace_draft_workflow_id' => $draft->id,
            'edit_remark' => 'Replacing used draft with updated version',
            'password' => 'Secret123!',
            'restart_scope' => 'none',
            'steps' => [['order_index' => 1, 'mode' => 'sequential', 'roles' => [
                ['auth_role_id' => 350, 'role_name' => 'Manager'],
            ]]],
        ])->assertCreated()->json('data.id');

        $client->getJson('/api/workflows/contract-types')->assertOk()
            ->assertJsonPath('data.0.active_workflow.id', $newId)
            ->assertJsonPath('data.0.draft_workflow', null);
        $this->assertDatabaseHas('approval_instances', ['workflow_id' => $draft->id, 'status' => 'in_progress']);
    }

    public function test_editing_workflow_with_existing_contracts_requires_password_and_edit_remark(): void
    {
        $this->fakeRolePermissions([350 => ['cms.contracts.view', 'cms.contracts.edit']]);
        [$category, $workflow] = $this->makeUsedWorkflow();
        $client = $this->withToken('admin-token');

        // Missing remark -> 422
        $client->putJson("/api/workflows/{$workflow->id}", [
            'contract_type_id' => $category->category_id,
            'name' => 'Updated chain',
            'status' => 'active',
            'steps' => [['order_index' => 1, 'mode' => 'sequential', 'roles' => [
                ['auth_role_id' => 350, 'role_name' => 'Manager'],
            ]]],
        ])->assertStatus(422)->assertJsonValidationErrors(['edit_remark']);

        // Missing password / edit_auth_token -> 403 password gate
        $client->putJson("/api/workflows/{$workflow->id}", [
            'contract_type_id' => $category->category_id,
            'name' => 'Updated chain',
            'status' => 'active',
            'edit_remark' => 'Fixing workflow title',
            'steps' => [['order_index' => 1, 'mode' => 'sequential', 'roles' => [
                ['auth_role_id' => 350, 'role_name' => 'Manager'],
            ]]],
        ])->assertStatus(403)->assertJsonPath('password_verification_required', true);

        // Wrong password -> 422
        $client->postJson('/api/workflows/verify-edit-password', [
            'contract_type_id' => $category->category_id,
            'password' => 'wrong-pass',
        ])->assertStatus(422);

        // Correct password -> returns short-lived edit_auth_token that unlocks edit
        $editToken = $client->postJson('/api/workflows/verify-edit-password', [
            'contract_type_id' => $category->category_id,
            'password' => 'Secret123!',
        ])->assertOk()->json('data.edit_auth_token');

        $client->putJson("/api/workflows/{$workflow->id}", [
            'contract_type_id' => $category->category_id,
            'name' => 'Updated chain',
            'status' => 'active',
            'edit_remark' => 'Fixing workflow title with password check',
            'edit_auth_token' => $editToken,
            'steps' => [['order_index' => 1, 'mode' => 'sequential', 'roles' => [
                ['auth_role_id' => 350, 'role_name' => 'Manager'],
            ]]],
        ])->assertOk()->assertJsonPath('data.edit_remark', 'Fixing workflow title with password check');
    }

    public function test_activating_workflow_restarts_selected_contracts_and_records_audit_logs(): void
    {
        $this->fakeRolePermissions([
            350 => ['cms.contracts.view', 'cms.contracts.edit'],
            351 => ['cms.contracts.view', 'cms.contracts.edit'],
        ], 'Sales & Marketing');

        [$category, $oldWorkflow, $oldStep] = $this->makeUsedWorkflow();
        $oldInstance = ApprovalInstance::where('workflow_id', $oldWorkflow->id)->firstOrFail();
        $oldTask = ApprovalTask::create([
            'instance_id' => $oldInstance->id,
            'step_id' => $oldStep->id,
            'auth_role_id' => 350,
            'status' => 'on_hold',
        ]);

        // Second pending contract (kept untouched when only first is picked)
        $otherContract = Contract::create([
            'category_id' => $category->category_id,
            'approval_status_id' => ContractApprovalStatus::where('status_name', 'Pending')->first()->approval_status_id,
            'bp_name' => 'Second Vendor', 'item_code' => 'ITM-2', 'description' => 'd',
            'serial_number' => 'SN-2', 'sbu_number' => 'SBU-2',
            'region_id' => DB::table('contract_regions')->first()->region_id,
            'start_date' => '2026-01-01', 'end_date' => '2026-12-31', 'created_by' => 2,
        ]);
        $otherInstance = ApprovalInstance::create([
            'contract_id' => $otherContract->contract_id,
            'workflow_id' => $oldWorkflow->id,
            'run_number' => 1,
            'current_step_id' => $oldStep->id,
            'status' => 'in_progress',
        ]);

        $client = $this->withToken('admin-token');

        $affectedRes = $client->getJson("/api/workflows/contract-types/{$category->category_id}/affected-contracts")
            ->assertOk();
        $this->assertCount(2, $affectedRes->json('data.contracts'));

        $editToken = $client->postJson('/api/workflows/verify-edit-password', [
            'contract_type_id' => $category->category_id,
            'password' => 'Secret123!',
        ])->assertOk()->json('data.edit_auth_token');

        $saveRes = $client->postJson('/api/workflows', [
            'contract_type_id' => $category->category_id,
            'name' => 'Emergency Backup Chain',
            'status' => 'active',
            'replace_active_workflow_id' => $oldWorkflow->id,
            'edit_remark' => 'Replaced missing manager role with CEO',
            'edit_auth_token' => $editToken,
            'restart_scope' => 'selected_contracts',
            'restart_contract_ids' => [$oldInstance->contract_id],
            'steps' => [['order_index' => 1, 'mode' => 'sequential', 'roles' => [
                ['auth_role_id' => 351, 'role_name' => 'CEO'],
            ]]],
        ])->assertCreated()
            ->assertJsonPath('meta.restarted_count', 1);

        $newWfId = $saveRes->json('data.id');

        // Selected contract moved to Run #2 on new workflow; prior instance superseded & task canceled
        $this->assertEquals('superseded', $oldInstance->fresh()->status);
        $this->assertEquals('canceled', $oldTask->fresh()->status);
        $newInstance = ApprovalInstance::where('contract_id', $oldInstance->contract_id)
            ->where('run_number', 2)
            ->first();
        $this->assertNotNull($newInstance);
        $this->assertEquals($newWfId, $newInstance->workflow_id);
        $this->assertEquals('in_progress', $newInstance->status);

        // Unselected contract remained on prior workflow
        $this->assertEquals('in_progress', $otherInstance->fresh()->status);
        $this->assertEquals($oldWorkflow->id, $otherInstance->fresh()->workflow_id);

        // Audit logs recorded for both workflow activation and contract restart
        $wfAudit = AuditLog::where('action', 'workflow_activated')->latest('id')->first();
        $this->assertNotNull($wfAudit);
        $this->assertSame('Replaced missing manager role with CEO', $wfAudit->new_data['edit_remark'] ?? null);
        $this->assertTrue((bool) ($wfAudit->new_data['password_verified'] ?? false));

        $restartAudit = AuditLog::where('action', 'approval_instance_restarted')->latest('id')->first();
        $this->assertNotNull($restartAudit);
        $this->assertSame('Replaced missing manager role with CEO', $restartAudit->new_data['reason'] ?? null);
    }

    public function test_standalone_restart_contract_on_active_workflow_and_blocks_approved(): void
    {
        $this->fakeAdminAuth('Super Admin', true, 'Sales & Marketing');
        [$category, $workflow] = $this->makeUsedWorkflow();
        $instance = ApprovalInstance::where('workflow_id', $workflow->id)->firstOrFail();

        $client = $this->withToken('admin-token');

        $client->postJson("/api/contracts/{$instance->contract_id}/approval-restart", [
            'reason' => 'Manager changed, restarting contract cleanly',
        ])->assertOk()->assertJsonPath('data.run_number', 2);

        $this->assertEquals('superseded', $instance->fresh()->status);

        // Approved contract cannot be restarted
        $approvedStatusId = ContractApprovalStatus::where('status_name', 'Approved')->first()->approval_status_id;
        Contract::where('contract_id', $instance->contract_id)->update([
            'approval_status_id' => $approvedStatusId,
            'internal_approved_at' => now(),
        ]);

        $client->postJson("/api/contracts/{$instance->contract_id}/approval-restart", [
            'reason' => 'Should fail on approved contract',
        ])->assertStatus(409);
    }

    public function test_delete_contract_type_requires_remark_blocks_active_and_archives_historical(): void
    {
        $this->fakeAdminAuth('Admin', true, 'Sales & Marketing');
        $client = $this->withToken('admin-token');

        // Unused type: missing remark rejected 422, then hard-deleted with remark
        $unused = $this->makeCategory('Unused Type');
        $client->deleteJson("/api/workflows/contract-types/{$unused->category_id}", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['reason']);

        $client->deleteJson("/api/workflows/contract-types/{$unused->category_id}", [
            'reason' => 'Created by mistake during setup',
        ])->assertOk()->assertJsonPath('mode', 'deleted');
        $this->assertDatabaseMissing('contract_categories', ['category_id' => $unused->category_id]);

        // Historical contract type with an unfinished contract is blocked (409)
        [$usedCat] = $this->makeUsedWorkflow();
        $client->deleteJson("/api/workflows/contract-types/{$usedCat->category_id}", [
            'reason' => 'Retiring old category',
        ])->assertStatus(409);

        // Once all contracts are approved, delete archives historical type instead of breaking records
        $approvedStatusId = ContractApprovalStatus::where('status_name', 'Approved')->first()->approval_status_id;
        Contract::where('category_id', $usedCat->category_id)->update([
            'approval_status_id' => $approvedStatusId,
            'internal_approved_at' => now(),
        ]);
        ApprovalInstance::whereHas('contract', fn ($q) => $q->where('category_id', $usedCat->category_id))
            ->update(['status' => 'approved']);

        $client->deleteJson("/api/workflows/contract-types/{$usedCat->category_id}", [
            'reason' => 'Phase out legacy service agreement category',
        ])->assertOk()->assertJsonPath('mode', 'archived');

        $this->assertDatabaseHas('contract_categories', ['category_id' => $usedCat->category_id, 'is_active' => false]);
        $this->assertNotNull(AuditLog::where('action', 'contract_type_archived')->first());

        // Re-adding a deactivated/archived name is rejected so old contracts
        // do not silently attach to a newly created type; Reactivate restores it.
        $client->postJson('/api/workflows/contract-types', ['category_name' => $usedCat->category_name])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['category_name']);

        // Explicit Reactivate endpoint restores the archived contract type cleanly.
        $client->postJson("/api/workflows/contract-types/{$usedCat->category_id}/reactivate")
            ->assertOk()
            ->assertJsonPath('data.contract_type_id', $usedCat->category_id)
            ->assertJsonPath('data.is_active', true);
    }

    public function test_use_as_template_creates_new_contract_type_and_draft_workflow(): void
    {
        $this->fakeAdminAuth();
        $sourceCategory = $this->makeCategory('Master Service');
        $source = Workflow::create(['contract_type_id' => $sourceCategory->category_id, 'name' => 'Master Flow', 'status' => 'active']);
        $step = WorkflowStep::create(['workflow_id' => $source->id, 'order_index' => 1, 'mode' => 'parallel']);
        WorkflowStepRole::create(['step_id' => $step->id, 'auth_role_id' => 350, 'role_name_snapshot' => 'Manager']);

        $res = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->postJson("/api/workflows/{$source->id}/duplicate", [
                'new_contract_type_name' => 'Custom Lab Lease',
                'name' => 'Custom Lab Lease Flow',
            ]);

        $res->assertStatus(201)
            ->assertJsonPath('data.name', 'Custom Lab Lease Flow')
            ->assertJsonPath('data.status', 'draft');

        $newTypeId = $res->json('data.contract_type_id');
        $this->assertNotEquals($sourceCategory->category_id, $newTypeId);
        $this->assertDatabaseHas('contract_categories', ['category_id' => $newTypeId, 'category_name' => 'Custom Lab Lease', 'is_active' => true]);
        $this->assertDatabaseHas('workflows', ['id' => $res->json('data.id'), 'contract_type_id' => $newTypeId, 'status' => 'draft']);
        $this->assertDatabaseHas('workflow_steps', ['workflow_id' => $res->json('data.id'), 'mode' => 'parallel']);
        // Original workflow stays active and untouched.
        $this->assertDatabaseHas('workflows', ['id' => $source->id, 'status' => 'active']);

        // Reject colliding active or archived name
        ContractCategory::create(['category_name' => 'Retired Lease', 'is_active' => false]);
        $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->postJson("/api/workflows/{$source->id}/duplicate", [
                'new_contract_type_name' => 'Retired Lease',
                'name' => 'Retired Copy',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['new_contract_type_name']);
    }

    public function test_deactivate_workflow_archives_type_and_falls_back_ongoing_contracts_to_manager(): void
    {
        $this->fakeAdminAuth('Admin', true, 'IT');
        [$category, $workflow] = $this->makeUsedWorkflow();
        $instance = ApprovalInstance::where('workflow_id', $workflow->id)->firstOrFail();
        $contract = Contract::findOrFail($instance->contract_id);

        ApprovalTask::create([
            'instance_id' => $instance->id,
            'step_id' => $workflow->steps()->first()->id,
            'auth_role_id' => 350,
            'status' => 'pending',
        ]);

        // Password verification required when contracts exist
        $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->postJson("/api/workflows/{$workflow->id}/deactivate", [
                'reason' => 'Retiring this contract type from service',
            ])
            ->assertStatus(403)
            ->assertJsonPath('password_verification_required', true);

        // Deactivate with valid password archives type & supersedes instance
        $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->postJson("/api/workflows/{$workflow->id}/deactivate", [
                'reason' => 'Retiring this contract type from service',
                'password' => 'Secret123!',
            ])
            ->assertOk()
            ->assertJsonPath('meta.contract_type_archived', true)
            ->assertJsonPath('meta.fallback_contracts_count', 1);

        $this->assertDatabaseHas('contract_categories', ['category_id' => $category->category_id, 'is_active' => false]);
        $this->assertEquals('superseded', $instance->fresh()->status);
        $this->assertDatabaseHas('approval_tasks', ['instance_id' => $instance->id, 'status' => 'canceled']);
        $this->assertNotNull($workflow->fresh()->superseded_at);

        // Deactivated contract type no longer appears in /lookups/categories
        $lookup = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->getJson('/api/lookups/categories')
            ->assertOk()
            ->json('data');
        $this->assertNotContains($category->category_name, $lookup);

        // Progress endpoint switches fallen-back contract to legacy Manager flow
        $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->getJson("/api/contracts/{$contract->contract_id}/approval-progress")
            ->assertOk()
            ->assertJsonPath('data.engine', false)
            ->assertJsonPath('data.current_step_roles.0', 'Manager');

        // Legacy Manager approval endpoint succeeds instead of throwing 409
        $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->patchJson("/api/contracts/{$contract->contract_id}/status", [
                'approval_status' => 'Approved',
            ])
            ->assertOk();
    }

    public function test_delete_historically_used_draft_archives_it_from_draft_list(): void
    {
        $this->fakeAdminAuth();
        [$category, $workflow] = $this->makeUsedWorkflow();
        $workflow->update(['status' => 'draft']);

        $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->deleteJson("/api/workflows/{$workflow->id}", [
                'reason' => 'Cleaning up superseded historical draft',
            ])
            ->assertOk();

        $this->assertNotNull($workflow->fresh()->superseded_at);

        $list = $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->getJson('/api/workflows/contract-types')
            ->assertOk()
            ->json('data');
        $row = collect($list)->firstWhere('contract_type_id', $category->category_id);
        $this->assertNull($row['draft_workflow']);
    }

    public function test_updating_unused_draft_on_clean_type_does_not_require_remark(): void
    {
        $this->fakeAdminAuth();
        $category = $this->makeCategory('Clean Draft Type');
        $draft = Workflow::create(['contract_type_id' => $category->category_id, 'name' => 'Initial Draft', 'status' => 'draft']);

        $this->withHeaders(['Authorization' => 'Bearer admin-token'])
            ->putJson("/api/workflows/{$draft->id}", [
                'contract_type_id' => $category->category_id,
                'name' => 'Updated Draft Name',
                'status' => 'draft',
                'steps' => [],
            ])
            ->assertOk()
            ->assertJsonPath('data.name', 'Updated Draft Name');
    }
}
