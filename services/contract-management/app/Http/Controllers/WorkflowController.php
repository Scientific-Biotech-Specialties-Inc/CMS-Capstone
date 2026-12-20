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
            ],
        ])->validate();

        $created = $this->workflowService->createContractType(
            $validated['category_name'],
            (int) $request->get('auth_id'),
            (string) $request->get('auth_role', '')
        );
        app(RealtimeEventPublisher::class)->publish('workflows', 'contract_type_created', $created['contract_type_id'] ?? null, null, (int) $request->get('auth_id'));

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
        $this->hydrateJsonBodyIfEmpty($request);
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
     * POST /workflows/contract-types/{id}/reactivate — restore a deactivated
     * contract type so it appears in dropdowns again.
     */
    public function reactivateContractType(Request $request, int $id)
    {
        $actorId = (int) $request->get('auth_id');
        $result = $this->workflowService->reactivateContractType(
            $id,
            $actorId,
            (string) $request->get('auth_role', '')
        );

        app(RealtimeEventPublisher::class)->publish('workflows', 'contract_type_reactivated', $id, null, $actorId);

        return response()->json([
            'data'    => $result,
            'message' => 'Contract type reactivated and restored to dropdowns.',
        ]);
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
        $existing = $this->workflowService->getWorkflow((int) $id);
        $hasContracts = Contract::where('category_id', (int) $request->input('contract_type_id', $existing->contract_type_id))->exists();
        $hasActive = \App\Models\Workflow::where('contract_type_id', $existing->contract_type_id)
            ->where('status', 'active')
            ->whereNull('superseded_at')
            ->exists();
        $isUnusedDraftOnCleanType = $existing->status === 'draft' && !$hasContracts && !$hasActive && !$existing->instances()->exists();
        $requiresRemark = !$isUnusedDraftOnCleanType || $request->input('status') === 'active';

        $validated = $this->validatePayload($request, $requiresRemark);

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
     * POST /workflows/{id}/deactivate — archive the contract type (hide from
     * dropdowns) and fall ongoing contracts back to default Manager approval.
     */
    public function deactivate(Request $request, $id)
    {
        $validated = $request->validate([
            'reason'          => ['required', 'string', 'min:5', 'max:500'],
            'edit_auth_token' => ['nullable', 'string', 'max:120'],
            'password'        => ['nullable', 'string'],
        ]);

        $workflow = $this->workflowService->getWorkflow((int) $id);
        $token = (string) ($request->bearerToken() ?: $request->cookie('access_token', ''));
        $sessionId = $request->header('X-Session-ID') ?: $request->cookie('session_id');
        $actorId = (int) $request->get('auth_id');
        $actorRole = (string) $request->get('auth_role', '');

        $this->assertEditAuthorizedIfContractsExist(
            $request,
            $actorId,
            (int) $workflow->contract_type_id,
            true,
            $token,
            $sessionId
        );

        $result = $this->workflowService->deactivateWorkflow(
            (int) $id,
            $actorId,
            trim($validated['reason']),
            $actorRole
        );

        app(RealtimeEventPublisher::class)->publish('workflows', 'deactivated', (int) $id, null, $actorId);
        if ($result['fallback_contracts_count'] > 0) {
            app(RealtimeEventPublisher::class)->publish('contracts', 'workflow_deactivated_fallback', null, null, $actorId);
        }

        return response()->json([
            'data' => $this->formatWorkflow($result['workflow']),
            'meta' => [
                'contract_type_id'         => $result['contract_type_id'],
                'contract_type_archived'   => true,
                'fallback_contracts_count' => $result['fallback_contracts_count'],
            ],
            'message' => 'Workflow deactivated and contract type archived.',
        ]);
    }

    /**
     * POST /workflows/{id}/duplicate — use an existing workflow as a template
     * to create a new draft workflow on a brand-new contract type (or an
     * existing target_contract_type_id for backward compatibility).
     */
    public function duplicate(Request $request, $id)
    {
        $request->validate([
            'new_contract_type_name'  => 'required_without:target_contract_type_id|nullable|string|max:255',
            'target_contract_type_id' => 'required_without:new_contract_type_name|nullable|integer|exists:contract_categories,category_id',
            'name'                    => 'required|string|max:255',
        ]);

        $actorId = (int) $request->get('auth_id');
        $actorRole = (string) $request->get('auth_role', '');
        $newTypeName = $request->filled('new_contract_type_name')
            ? trim((string) $request->input('new_contract_type_name'))
            : null;

        $workflow = $this->workflowService->duplicateWorkflow(
            (int) $id,
            $request->filled('target_contract_type_id') ? (int) $request->input('target_contract_type_id') : null,
            trim((string) $request->input('name')),
            $actorId,
            $newTypeName,
            $actorRole
        );

        app(RealtimeEventPublisher::class)->publish('workflows', 'duplicated', $workflow->id, null, $actorId);

        return response()->json(['data' => $this->formatWorkflow($workflow)], 201);
    }

    /**
     * DELETE /workflows/{id} — hard-deletes unused workflows, or archives
     * historically-run drafts out of the Drafts list.
     */
    public function destroy(Request $request, $id)
    {
        $this->hydrateJsonBodyIfEmpty($request);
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

    /**
     * PHP's built-in server / certain proxies do not always parse JSON bodies on
     * HTTP DELETE requests; fall back to php://input and query string safely.
     */
    private function hydrateJsonBodyIfEmpty(Request $request): void
    {
        if (!$request->filled('reason')) {
            $raw = file_get_contents('php://input');
            if ($raw) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $request->merge($decoded);
                }
            }
        }
        if (!$request->filled('reason') && $request->query('reason')) {
            $request->merge(['reason' => (string) $request->query('reason')]);
        }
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
