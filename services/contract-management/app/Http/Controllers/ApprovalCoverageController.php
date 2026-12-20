<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ApprovalInstance;
use App\Models\ApprovalTask;
use App\Models\Contract;
use App\Models\RoleFallbackRule;
use App\Services\ApprovalEngineService;
use App\Services\AuditLogService;
use App\Services\RoleProxyService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApprovalCoverageController extends Controller
{
    public function __construct(
        private readonly ApprovalEngineService $engine,
        private readonly RoleProxyService $roleProxy,
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * GET /workflows/coverage/stuck-tasks — lists active on-hold, escalated,
     * and stale pending tasks after reconciling any newly-covered on_hold tasks.
     */
    public function stuckTasks(Request $request): JsonResponse
    {
        $instances = ApprovalInstance::where('status', 'in_progress')
            ->whereHas('tasks', fn ($q) => $q->where('status', 'on_hold'))
            ->get();

        foreach ($instances as $instance) {
            $this->engine->reconcileOnHoldTasks($instance);
        }

        $staleHours = max(1, (int) $request->query('stale_hours', 48));

        return response()->json([
            'data' => $this->engine->listStuckTasks($staleHours),
        ]);
    }

    /**
     * GET /workflows/coverage/users — active auth-module users for backup pickers.
     */
    public function users(Request $request): JsonResponse
    {
        $token = (string) ($request->bearerToken() ?: $request->cookie('access_token', ''));
        $sessionId = $request->header('X-Session-ID') ?: $request->cookie('session_id');

        return response()->json([
            'data' => $this->roleProxy->listActiveUsers($token, $sessionId),
        ]);
    }

    /**
     * GET /workflows/coverage/fallbacks — all configured global role fallback rules.
     */
    public function fallbacks(): JsonResponse
    {
        return response()->json([
            'data' => RoleFallbackRule::orderBy('role_name_snapshot')->get(),
        ]);
    }

    /**
     * PUT /workflows/coverage/fallbacks/{authRoleId} — set or update fallback rule.
     */
    public function upsertFallback(Request $request, int $authRoleId): JsonResponse
    {
        $validated = $request->validate([
            'role_name_snapshot' => ['nullable', 'string', 'max:120'],
            'fallback_role_id'   => ['nullable', 'integer', 'different:authRoleId'],
            'fallback_role_name' => ['nullable', 'string', 'max:120'],
            'fallback_user_id'   => ['nullable', 'integer'],
            'fallback_user_name' => ['nullable', 'string', 'max:160'],
            'is_active'          => ['boolean'],
            'reason'             => ['required', 'string', 'min:5', 'max:500'],
        ]);

        if (empty($validated['fallback_role_id']) && empty($validated['fallback_user_id'])) {
            return response()->json([
                'message' => 'Select either a fallback role or a backup user.',
            ], 422);
        }

        if (!empty($validated['fallback_role_id']) && (int) $validated['fallback_role_id'] === $authRoleId) {
            return response()->json([
                'message' => 'Fallback role cannot be the same as the primary role.',
            ], 422);
        }

        $existing = RoleFallbackRule::where('auth_role_id', $authRoleId)->first();
        $old = $existing ? $existing->toArray() : [];
        $reason = trim($validated['reason']);

        $rule = RoleFallbackRule::updateOrCreate(
            ['auth_role_id' => $authRoleId],
            [
                'role_name_snapshot' => $validated['role_name_snapshot'] ?? null,
                'fallback_role_id'   => $validated['fallback_role_id'] ?? null,
                'fallback_role_name' => $validated['fallback_role_name'] ?? null,
                'fallback_user_id'   => $validated['fallback_user_id'] ?? null,
                'fallback_user_name' => $validated['fallback_user_name'] ?? null,
                'is_active'          => $validated['is_active'] ?? true,
                'updated_by'         => (int) $request->get('auth_id'),
            ]
        );

        $this->auditLogService->log(
            'role_fallback_updated',
            'RoleFallbackRule',
            $rule->id,
            (int) $request->get('auth_id'),
            $old,
            array_merge($rule->toArray(), [
                'reason'     => $reason,
                'actor_role' => (string) $request->get('auth_role', ''),
            ])
        );

        // Immediately resume any on_hold tasks waiting on this role.
        $instances = ApprovalInstance::where('status', 'in_progress')
            ->whereHas('tasks', fn ($q) => $q->where('status', 'on_hold')->where('auth_role_id', $authRoleId))
            ->get();
        foreach ($instances as $instance) {
            $this->engine->reconcileOnHoldTasks($instance);
        }

        return response()->json(['data' => $rule]);
    }

    /**
     * DELETE /workflows/coverage/fallbacks/{authRoleId}
     */
    public function destroyFallback(Request $request, int $authRoleId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $rule = RoleFallbackRule::where('auth_role_id', $authRoleId)->firstOrFail();
        $old = $rule->toArray();
        $ruleId = $rule->id;
        $rule->delete();

        $this->auditLogService->log(
            'role_fallback_deleted',
            'RoleFallbackRule',
            $ruleId,
            (int) $request->get('auth_id'),
            $old,
            [
                'reason'     => trim($validated['reason']),
                'actor_role' => (string) $request->get('auth_role', ''),
            ]
        );

        return response()->json(['message' => 'Fallback rule removed.']);
    }

    /**
     * POST /workflows/coverage/proxy-delegation — create an Admin proxy
     * delegation in auth-module and immediately resume matching on_hold tasks.
     */
    public function createProxyDelegation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'role_id'           => ['required', 'integer'],
            'delegate_user_id'  => ['required', 'integer'],
            'delegator_user_id' => ['nullable', 'integer'],
            'start_date'        => ['required', 'date'],
            'end_date'          => ['required', 'date'],
            'reason'            => ['required', 'string', 'max:500'],
        ]);

        $token = (string) ($request->bearerToken() ?: $request->cookie('access_token', ''));
        $sessionId = $request->header('X-Session-ID') ?: $request->cookie('session_id');

        $result = $this->roleProxy->createProxyDelegation($validated, $token, $sessionId);
        if (!$result['ok']) {
            return response()->json([
                'message' => $result['message'],
                'errors'  => $result['errors'] ?? [],
            ], $result['status'] ?? 502);
        }

        $this->auditLogService->log(
            'proxy_delegation_created',
            'ProxyDelegation',
            (int) ($result['data']['id'] ?? $validated['role_id']),
            (int) $request->get('auth_id'),
            [],
            [
                'role_id'          => (int) $validated['role_id'],
                'delegate_user_id' => (int) $validated['delegate_user_id'],
                'start_date'       => $validated['start_date'],
                'end_date'         => $validated['end_date'],
                'reason'           => trim($validated['reason']),
                'actor_role'       => (string) $request->get('auth_role', ''),
            ]
        );

        $roleId = (int) $validated['role_id'];
        $instances = ApprovalInstance::where('status', 'in_progress')
            ->whereHas('tasks', fn ($q) => $q->where('status', 'on_hold')->where('auth_role_id', $roleId))
            ->get();
        foreach ($instances as $instance) {
            $this->engine->reconcileOnHoldTasks($instance);
        }

        return response()->json(['data' => $result['data']], 201);
    }

    /**
     * POST /contracts/{id}/approval-tasks/{taskId}/escalate — Option E.
     */
    public function escalate(Request $request, string $id, int $taskId): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $task = $this->resolveContractTask($id, $taskId);
        $contract = $task->instance?->contract;
        if ($contract && $contract->isExpiredReadOnly()) {
            return response()->json(['message' => Contract::EXPIRED_READONLY_MESSAGE], 422);
        }

        $actorRole = (string) $request->get('auth_role', '');
        $actorId = (int) $request->get('auth_id');
        if (in_array($actorRole, ['Admin', 'Super Admin'], true)) {
            return response()->json(['message' => 'Only the contract owner can escalate an approval task.'], 403);
        }
        if (!$contract || $contract->created_by === null || (int) $contract->created_by !== $actorId) {
            return response()->json(['message' => 'Only the contract owner can escalate an approval task.'], 403);
        }
        $approvalStatus = $contract->approvalStatus?->status_name;
        if (in_array($approvalStatus, ['Approved', 'Rejected'], true)) {
            return response()->json(['message' => 'Only pending contracts can be escalated.'], 422);
        }
        if (!in_array($task->status, ['pending', 'on_hold'], true)) {
            return response()->json(['message' => 'Only pending or on-hold tasks can be escalated.'], 422);
        }
        if ($task->status === 'pending' && $task->created_at && $task->created_at->gt(now()->subHours(48))) {
            return response()->json([
                'message' => 'A pending task can only be escalated after 48 hours without a decision.',
            ], 422);
        }

        $updated = $this->engine->escalateTask(
            $task,
            $actorId,
            trim($validated['reason']),
            $actorRole
        );

        return response()->json(['data' => $updated]);
    }

    /**
     * POST /contracts/{id}/approval-tasks/{taskId}/reassign — Option A.
     */
    public function reassign(Request $request, string $id, int $taskId): JsonResponse
    {
        $validated = $request->validate([
            'user_id' => ['required', 'integer'],
            'reason'  => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $task = $this->resolveContractTask($id, $taskId);
        if ($task->instance?->contract?->isExpiredReadOnly()) {
            return response()->json(['message' => Contract::EXPIRED_READONLY_MESSAGE], 422);
        }
        $updated = $this->engine->reassignTask(
            $task,
            (int) $validated['user_id'],
            (int) $request->get('auth_id'),
            trim($validated['reason']),
            (string) $request->get('auth_role', '')
        );

        return response()->json(['data' => $updated]);
    }

    /**
     * POST /contracts/{id}/approval-tasks/{taskId}/override — Option A + E.
     */
    public function override(Request $request, string $id, int $taskId): JsonResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'string', 'in:approved,rejected'],
            'reason'   => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $task = $this->resolveContractTask($id, $taskId);
        if ($task->instance?->contract?->isExpiredReadOnly()) {
            return response()->json(['message' => Contract::EXPIRED_READONLY_MESSAGE], 422);
        }
        $updated = $this->engine->adminOverrideDecision(
            $task,
            (int) $request->get('auth_id'),
            $validated['decision'],
            trim($validated['reason']),
            (string) $request->get('auth_role', '')
        );

        return response()->json(['data' => $updated]);
    }

    private function resolveContractTask(string $contractIdentifier, int $taskId): ApprovalTask
    {
        $contract = Contract::where('contract_code', $contractIdentifier)
            ->orWhere('contract_id', is_numeric($contractIdentifier) ? (int) $contractIdentifier : 0)
            ->firstOrFail();

        return ApprovalTask::whereHas('instance', function ($q) use ($contract) {
            $q->where('contract_id', $contract->contract_id);
        })->findOrFail($taskId);
    }
}
