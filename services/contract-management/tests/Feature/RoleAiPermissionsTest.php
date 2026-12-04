<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\RoleAiPermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class RoleAiPermissionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Http::fake([
            '*/internal/verify-token' => function ($request) {
                [$id, $role] = match ($request['token']) {
                    'admin-one' => [1, 'Admin'],
                    'admin-two' => [2, 'Admin'],
                    'super-admin' => [3, 'Super Admin'],
                    'employee-one' => [10, 'Employee'],
                    'manager-one' => [11, 'Manager'],
                    'sales-one' => [12, 'Sales'],
                    default => [99, 'Employee'],
                };

                return Http::response([
                    'valid' => true,
                    'user' => [
                        'id' => $id,
                        'role' => $role,
                        'department' => 'Sales & Marketing',
                        'permissions' => ['cms.contracts.view'],
                    ],
                ]);
            },
        ]);
    }

    public function test_migration_seeds_sales_defaults_and_admin_gets_all_ai_slugs(): void
    {
        $this->withToken('sales-one')
            ->getJson('/api/me/ai-permissions')
            ->assertOk()
            ->assertJsonPath('data', [
                'cms.ai.ocr',
                'cms.ai.contract_generator',
            ]);

        $this->withToken('employee-one')
            ->getJson('/api/me/ai-permissions')
            ->assertOk()
            ->assertJsonPath('data', []);

        $this->withToken('admin-one')
            ->getJson('/api/me/ai-permissions')
            ->assertOk()
            ->assertJsonPath('data', RoleAiPermission::ALLOWED_SLUGS);
    }

    public function test_admin_can_persist_role_ai_permissions_and_second_admin_sees_same_state(): void
    {
        $this->withToken('admin-one')
            ->putJson('/api/roles/Employee/ai-permissions', [
                'permissions' => ['cms.ai.contract_generator', 'cms.ai.ocr'],
            ])
            ->assertOk()
            ->assertJsonPath('data.role_name', 'Employee')
            ->assertJsonPath('data.permissions', ['cms.ai.contract_generator', 'cms.ai.ocr']);

        // Second admin (separate session/browser) sees the persisted map immediately
        $this->withToken('admin-two')
            ->getJson('/api/roles/ai-permissions')
            ->assertOk()
            ->assertJsonPath('data.Employee', ['cms.ai.contract_generator', 'cms.ai.ocr'])
            ->assertJsonPath('data.Sales', ['cms.ai.ocr', 'cms.ai.contract_generator']);

        // Newly created/logged-in Employee receives the persisted AI permissions
        $this->withToken('employee-one')
            ->getJson('/api/me/ai-permissions')
            ->assertOk()
            ->assertJsonPath('data', ['cms.ai.contract_generator', 'cms.ai.ocr']);

        // Admin can clear all AI permissions for a role
        $this->withToken('super-admin')
            ->putJson('/api/roles/Employee/ai-permissions', [
                'permissions' => [],
            ])
            ->assertOk()
            ->assertJsonPath('data.permissions', []);

        $this->withToken('employee-one')
            ->getJson('/api/me/ai-permissions')
            ->assertOk()
            ->assertJsonPath('data', []);
    }

    public function test_non_admin_cannot_read_or_modify_role_ai_permissions_matrix(): void
    {
        $this->withToken('employee-one')
            ->getJson('/api/roles/ai-permissions')
            ->assertForbidden();

        $this->withToken('manager-one')
            ->putJson('/api/roles/Employee/ai-permissions', [
                'permissions' => ['cms.ai.contract_generator'],
            ])
            ->assertForbidden();
    }

    public function test_update_rejects_unknown_ai_permission_slugs(): void
    {
        $this->withToken('admin-one')
            ->putJson('/api/roles/Manager/ai-permissions', [
                'permissions' => ['cms.ai.not_real'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['permissions.0']);
    }
}
