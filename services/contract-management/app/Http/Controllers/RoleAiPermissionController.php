<?php

namespace App\Http\Controllers;

use App\Models\RoleAiPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class RoleAiPermissionController extends Controller
{
    /**
     * Return AI feature permission slugs granted to the authenticated user's role.
     */
    public function me(Request $request): JsonResponse
    {
        $roleName = trim((string) $request->get('auth_role', ''));
        if ($roleName === '') {
            return response()->json(['data' => []]);
        }

        if (in_array($roleName, ['Admin', 'Super Admin'], true)) {
            return response()->json(['data' => RoleAiPermission::ALLOWED_SLUGS]);
        }

        $slugs = RoleAiPermission::query()
            ->where('role_name', $roleName)
            ->orderBy('id')
            ->pluck('permission_slug')
            ->values()
            ->all();

        return response()->json(['data' => $slugs]);
    }

    /**
     * Return AI feature permissions grouped by role name for the Roles & Permissions matrix.
     */
    public function index(): JsonResponse
    {
        $grouped = [];

        foreach (RoleAiPermission::query()->orderBy('role_name')->orderBy('id')->get() as $row) {
            $grouped[$row->role_name][] = $row->permission_slug;
        }

        return response()->json(['data' => (object) $grouped]);
    }

    /**
     * Replace the AI feature permission slugs assigned to a given role.
     */
    public function update(Request $request, string $roleName): JsonResponse
    {
        $resolvedRole = trim(rawurldecode($roleName));
        if ($resolvedRole === '') {
            return response()->json(['message' => 'Role name is required.'], 422);
        }

        $validated = $request->validate([
            'permissions' => ['present', 'array'],
            'permissions.*' => ['string', Rule::in(RoleAiPermission::ALLOWED_SLUGS)],
        ]);

        $slugs = array_values(array_unique($validated['permissions']));

        DB::transaction(function () use ($resolvedRole, $slugs): void {
            RoleAiPermission::query()->where('role_name', $resolvedRole)->delete();

            if ($slugs !== []) {
                $now = now();
                RoleAiPermission::query()->insert(array_map(
                    fn (string $slug) => [
                        'role_name' => $resolvedRole,
                        'permission_slug' => $slug,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ],
                    $slugs
                ));
            }
        });

        return response()->json([
            'data' => [
                'role_name' => $resolvedRole,
                'permissions' => $slugs,
            ],
        ]);
    }
}
