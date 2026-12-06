<?php

namespace App\Http\Controllers;

use App\Models\Contract;
use App\Models\ContractCategory;
use App\Models\WorkflowStep;
use App\Services\ApprovalEngineService;
use App\Services\AuthService;
use App\Services\RealtimeEventPublisher;
use App\Services\RoleProxyService;
use App\Services\WorkflowService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Admin/Super Admin Workflow Builder endpoints (Phase 4). Gated by
 * 'role:Admin,Super Admin' in routes/api.php.
 */
class WorkflowController extends Controller
{
    public function __construct(
        protected WorkflowService $workflowService,
        protected RoleProxyService $roleProxy,
        protected ApprovalEngineService $approvalEngine,
        protected AuthService $authService,
    ) {
    }

    /**
     * GET /workflows/contract-types — list every contract type with its
     * active/draft workflow summary, for the builder's landing list.
     */
    public function contractTypes(Request $request)
    {
        return response()->json([
            'data' => $this->workflowService->listContractTypesWithWorkflows(),
        ]);
    }

    /**
     * POST /workflows/contract-types — add a new contract category/type.
     */
    public function storeContractType(Request $request)
    {
        $request->merge([
            'category_name' => trim((string) $request->input('category_name', '')),
        ]);

        $validated = Validator::make($request->all(), [
            'category_name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('contract_categories', 'category_name')->where('is_active', 1),
            ],
        ])->validate();

        $created = $this->workflowService->createContractType(
            $validated['category_name'],
            (int) $request->get('auth_id'),
            (string) $request->get('auth_role', '')
        );
        app(RealtimeEventPublisher::class)->publish('workflows', 'contract_type_created', $created->category_id ?? null, null, (int) $request->get('auth_id'));

        return response()->json(['data' => $created], 201);
    }

    /**
     * GET /workflows/contract-types/{id}/affected-contracts — list unfinished
     * contracts in this contract type eligible to restart when editing.
     */
    public function affectedContracts(int $id)
    {
        ContractCategory::findOrFail($id);

        return response()->json([
            'data' => $this->approvalEngine->listAffectedContractsForType($id),
        ]);
    }

    /**
     * DELETE /workflows/contract-types/{id} — delete unused contract type
     * or archive historically used type, requiring audit remark.
     */
    public function destroyContractType(Request $request, int $id)
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $result = $this->workflowService->deleteContractType(
            $id,
            (int) $request->get('auth_id'),
            trim($validated['reason']),
            (string) $request->get('auth_role', '')
        );

        app(RealtimeEventPublisher::class)->publish('workflows', 'contract_type_deleted', $id, null, (int) $request->get('auth_id'));

        return response()->json($result);
    }

    /**
     * POST /workflows/verify-edit-password — re-authenticate admin password
     * before allowing edits to workflows that already have contracts.
     */
    public function verifyEditPassword(Request $request)
    {
        $validated = $request->validate([
            'contract_type_id' => 'required|integer|exists:contract_categories,category_id',
            'password'         => 'required|string|min:1',
        ]);

        $token = (string) ($request->bearerToken() ?: $request->cookie('access_token', ''));
        $sessionId = $request->header('X-Session-ID') ?: $request->cookie('session_id');
        $res = $this->authService->verifyPassword($validated['password'], $token, $sessionId);

        if (!$res['ok']) {
            return response()->json(['message' => $res['message']], $res['status']);
        }

        $actorId = (int) $request->get('auth_id');
        $typeId = (int) $validated['contract_type_id'];
        $editToken = Str::random(40);
        Cache::put($this->editAuthCacheKey($actorId, $typeId, $editToken), true, now()->addMinutes(15));

        return response()->json([
            'data' => [
                'edit_auth_token'    => $editToken,
                'expires_in_seconds' => 900,
            ],
        ]);
    }

    /**
     * GET /workflows/assignable-roles — proxies auth-module's role list
     * for the Role Picker dialog.
     */
    public function assignableRoles(Request $request)
    {
        $token = $request->bearerToken();
        $sessionId = $request->header('X-Session-ID') ?: $request->cookie('session_id');

        return response()->json([
            'data' => $this->roleProxy->listRoles($token, $sessionId),
        ]);
    }

    /**
     * GET /workflows/{id} — a single workflow with its steps and roles.
     */
    public function show(Request $request, $id)
    {
        return response()->json([
            'data' => $this->formatWorkflow($this->workflowService->getWorkflow((int) $id)),
        ]);
    }

    /**
     * POST /workflows — create a new workflow (draft or active).
     */
    public function store(Request $request)
    {
        $isReplacement = $request->filled('replace_active_workflow_id') || $request->filled('replace_draft_workflow_id');
        $validated = $this->validatePayload($request, $isReplacement);

        $token = (string) ($request->bearerToken() ?: $request->cookie('access_token', ''));
        $sessionId = $request->header('X-Session-ID') ?: $request->cookie('session_id');
        $actorId = (int) $request->get('auth_id');
        $actorRole = (string) $request->get('auth_role', '');

        $guardSensitive = $isReplacement || (($validated['status'] ?? 'draft') === 'active');
        $validated['_password_verified'] = $this->assertEditAuthorizedIfContractsExist(
            $request,
            $actorId,
            (int) $validated['contract_type_id'],
            $guardSensitive,
            $token,
            $sessionId
        );

        $workflow = $this->workflowService->saveWorkflow($validated, null, $actorId, $token, $sessionId, $actorRole);
        $restarted = (array) ($workflow->getAttribute('restarted_contracts') ?? []);

        app(RealtimeEventPublisher::class)->publish('workflows', 'created', $workflow->id, null, $actorId);
        if (!empty($restarted)) {
            app(RealtimeEventPublisher::class)->publish('contracts', 'workflow_restarted', null, null, $actorId);
        }

        return response()->json([
            'data' => $this->formatWorkflow($workflow),
            'meta' => [
                'restarted_count'     => count($restarted),
                'restarted_contracts' => $restarted,
            ],
        ], 201);
    }

    /**
     * PUT /workflows/{id} — update an existing workflow (full step replace).
     */
    public function update(Request $request, $id)
    {
        $validated = $this->validatePayload($request, true);

        $token = (string) ($request->bearerToken() ?: $request->cookie('access_token', ''));
        $sessionId = $request->header('X-Session-ID') ?: $request->cookie('session_id');
        $actorId = (int) $request->get('auth_id');
        $actorRole = (string) $request->get('auth_role', '');

        $validated['_password_verified'] = $this->assertEditAuthorizedIfContractsExist(
            $request,
            $actorId,
            (int) $validated['contract_type_id'],
            true,
            $token,
            $sessionId
        );

        $workflow = $this->workflowService->saveWorkflow($validated, (int) $id, $actorId, $token, $sessionId, $actorRole);
        $restarted = (array) ($workflow->getAttribute('restarted_contracts') ?? []);

        app(RealtimeEventPublisher::class)->publish('workflows', 'updated', $workflow->id, null, $actorId);
        if (!empty($restarted)) {
            app(RealtimeEventPublisher::class)->publish('contracts', 'workflow_restarted', null, null, $actorId);
        }

        return response()->json([
            'data' => $this->formatWorkflow($workflow),
            'meta' => [
                'restarted_count'     => count($restarted),
                'restarted_contracts' => $restarted,
            ],
        ]);
    }

    /**
     * POST /workflows/{id}/duplicate — one-time duplication onto a
     * different contract type, as a new draft (decision #10).
     */
    public function duplicate(Request $request, $id)
    {
        $request->validate([
            'target_contract_type_id' => 'required|integer|exists:contract_categories,category_id',
            'name' => 'required|string|max:255',
        ]);

        $actorId = (int) $request->get('auth_id');

        $workflow = $this->workflowService->duplicateWorkflow(
            (int) $id,
            (int) $request->input('target_contract_type_id'),
            $request->input('name'),
            $actorId
        );

        app(RealtimeEventPublisher::class)->publish('workflows', 'duplicated', $workflow->id, null, $actorId);

        return response()->json(['data' => $this->formatWorkflow($workflow)], 201);
    }

    /**
     * DELETE /workflows/{id} — only allowed if no contract has ever run
     * through it (no approval_instances reference it).
     */
    public function destroy(Request $request, $id)
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:500'],
        ]);

        $this->workflowService->deleteWorkflow(
            (int) $id,
            (int) $request->get('auth_id'),
            trim($validated['reason']),
            (string) $request->get('auth_role', '')
        );

        app(RealtimeEventPublisher::class)->publish('workflows', 'deleted', $id, null, (int) $request->get('auth_id'));

        return response()->json(['message' => 'Workflow deleted successfully.']);
    }

    private function validatePayload(Request $request, bool $requiresRemark): array
    {
        $validator = Validator::make($request->all(), [
            'contract_type_id'                     => 'required|integer|exists:contract_categories,category_id',
            'name'                                 => 'required|string|max:255',
            'status'                               => 'required|string|in:draft,active',
            'replace_active_workflow_id'           => 'sometimes|prohibited_unless:status,active|integer|min:1',
            'replace_draft_workflow_id'            => 'sometimes|integer|min:1',
            'resubmit_mode'                        => 'nullable|string|in:restart,resume_at_rejected',
            'edit_remark'                          => ($requiresRemark ? 'required' : 'nullable') . '|string|min:5|max:500',
            'edit_auth_token'                      => 'nullable|string|max:120',
            'password'                             => 'nullable|string',
            'restart_scope'                        => 'nullable|string|in:none,selected_contracts,all_in_progress',
            'restart_contract_ids'                 => 'required_if:restart_scope,selected_contracts|array',
            'restart_contract_ids.*'               => 'required',
            'steps'                                => 'array',
            'steps.*.order_index'                  => 'required_with:steps|integer|min:1',
            'steps.*.mode'                         => 'required_with:steps|string|in:sequential,parallel',
            'steps.*.roles'                        => 'array',
            'steps.*.roles.*.auth_role_id'         => 'required_with:steps.*.roles|integer',
            'steps.*.roles.*.role_name'            => 'required_with:steps.*.roles|string',
            'execution_reviewers'                  => 'nullable|array:SBSI Review,Client Review,For Signing,Signed',
            'execution_reviewers.*'                => 'array|max:10',
            'execution_reviewers.*.*.auth_role_id' => 'required|integer|min:1',
            'execution_reviewers.*.*.role_name'    => 'required|string|max:255',
        ]);

        return $validator->validate();
    }

    private function assertEditAuthorizedIfContractsExist(
        Request $request,
        int $actorId,
        int $categoryId,
        bool $guardSensitive,
        string $token,
        ?string $sessionId
    ): bool {
        if (!$guardSensitive || !Contract::where('category_id', $categoryId)->exists()) {
            return false;
        }

        $editToken = trim((string) $request->input('edit_auth_token', ''));
        if ($editToken !== '' && Cache::has($this->editAuthCacheKey($actorId, $categoryId, $editToken))) {
            return true;
        }

        $password = (string) $request->input('password', '');
        if ($password !== '') {
            $res = $this->authService->verifyPassword($password, $token, $sessionId);
            if (!$res['ok']) {
                throw new HttpResponseException(response()->json(['message' => $res['message']], $res['status']));
            }
            return true;
        }

        throw new HttpResponseException(response()->json([
            'message' => 'Password verification is required before editing a workflow for a contract type with existing contracts.',
            'password_verification_required' => true,
        ], 403));
    }

    private function editAuthCacheKey(int $actorId, int $categoryId, string $token): string
    {
        return "wf_edit_auth:{$actorId}:{$categoryId}:" . hash('sha256', $token);
    }

    private function formatWorkflow($workflow): array
    {
        return [
            'id'                  => $workflow->id,
            'contract_type_id'    => $workflow->contract_type_id,
            'name'                => $workflow->name,
            'status'              => $workflow->status,
            'has_runs'            => $workflow->instances()->exists(),
            'resubmit_mode'       => $workflow->resubmit_mode,
            'edit_remark'         => $workflow->edit_remark,
            'execution_reviewers' => $workflow->execution_reviewers,
            'steps'               => $workflow->steps->map(fn (WorkflowStep $step) => [
                'id'          => $step->id,
                'order_index' => $step->order_index,
                'mode'        => $step->mode,
                'roles'       => $step->workflowStepRoles->map(fn ($r) => [
                    'id'           => $r->id,
                    'auth_role_id' => $r->auth_role_id,
                    'role_name'    => $r->role_name_snapshot,
                ])->values(),
            ])->values(),
        ];
    }
}
