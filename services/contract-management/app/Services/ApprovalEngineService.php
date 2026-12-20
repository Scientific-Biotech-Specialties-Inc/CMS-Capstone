<?php

namespace App\Services;

use App\Models\ApprovalInstance;
use App\Models\ApprovalTask;
use App\Models\Contract;
use App\Models\ContractApprovalStatus;
use App\Models\RoleFallbackRule;
use App\Models\Workflow;
use App\Models\WorkflowStep;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Dynamic Approval Workflow Engine runtime (Phase 5). Routes a contract
 * through its contract type's ACTIVE workflow, if one exists. Entirely
 * additive and gated by config('services.features.workflow_engine_enabled')
 * — with the flag off, or for a contract type with no active workflow,
 * nothing in this service is ever invoked and contracts behave exactly as
 * they did before this phase (the legacy single-manager-approval flow in
 * ContractController).
 */
class ApprovalEngineService
{
    public function __construct(
        protected RoleProxyService $roleProxy,
        protected NotificationService $notificationService,
        protected ?AuditLogService $auditLogService = null,
    ) {
        $this->auditLogService ??= app(AuditLogService::class);
    }

    public function isEnabled(): bool
    {
        return (bool) config('services.features.workflow_engine_enabled');
    }

    /**
     * The active workflow for a contract type, or null (legacy flow).
     */
    public function resolveActiveWorkflow(int $contractTypeId): ?Workflow
    {
        return Workflow::with('steps.workflowStepRoles')
            ->where('contract_type_id', $contractTypeId)
            ->where('status', 'active')
            ->first();
    }

    /**
     * Does this contract currently have an in-progress or revisions-required
     * engine instance? Used by ContractController to decide whether the
     * legacy updateStatus() endpoint must defer to the engine instead
     * (see guardLegacyStatusUpdate()).
     */
    public function hasActiveInstance(int $contractId): bool
    {
        return ApprovalInstance::where('contract_id', $contractId)
            ->awaitingOutcome()
            ->exists();
    }

    /**
     * Blocks the legacy manager approve/reject endpoint for a contract
     * that is being routed through the engine, pointing the caller at the
     * task-decision endpoint instead. Called from ContractController;
     * throwing here is deliberate — the controller performs no other work
     * once an engine instance exists for the contract.
     */
    public function guardLegacyStatusUpdate(int $contractId): void
    {
        if ($this->hasActiveInstance($contractId)) {
            throw new HttpResponseException(response()->json([
                'message' => 'This contract is being routed through an approval workflow. Act on the pending approval task instead of the legacy status endpoint.',
            ], 409));
        }
    }

    /**
     * Starts run #1 of a contract's approval instance. Called from
     * ContractController::store() right after a contract is created, only
     * when isEnabled() and the contract's category has an active workflow.
     */
    public function startInstance(Contract $contract, Workflow $workflow): ApprovalInstance
    {
        return DB::transaction(function () use ($contract, $workflow) {
            $instance = ApprovalInstance::create([
                'contract_id' => $contract->contract_id,
                'workflow_id' => $workflow->id,
                'run_number'  => 1,
                'status'      => 'in_progress',
                'draft_document_id' => $contract->execution_draft_id,
            ]);

            $firstStep = $workflow->steps->sortBy('order_index')->first();
            if ($firstStep) {
                $this->enterStep($instance, $firstStep);
            }

            return $instance->refresh();
        });
    }

    /**
     * Resubmission after a rejection (spec 5.5 / decision #11): creates a
     * NEW ApprovalInstance (run_number incremented), leaving the rejected
     * run's tasks untouched as history. Starts at step 1 (resubmit_mode =
     * 'restart', the default) or at the step that rejected
     * ('resume_at_rejected').
     */
    public function resubmit(Contract $contract, bool $restartApproved = false): ?ApprovalInstance
    {
        $lastInstance = ApprovalInstance::where('contract_id', $contract->contract_id)
            ->orderByDesc('run_number')
            ->first();

        if (!$lastInstance || $lastInstance->status !== ($restartApproved ? 'approved' : 'revisions_required')) {
            return null;
        }

        $workflow = Workflow::with('steps.workflowStepRoles')->find($lastInstance->workflow_id);
        if (!$workflow) {
            return null;
        }

        return DB::transaction(function () use ($contract, $workflow, $lastInstance, $restartApproved) {
            $newInstance = ApprovalInstance::create([
                'contract_id' => $contract->contract_id,
                'workflow_id' => $workflow->id,
                'run_number'  => $lastInstance->run_number + 1,
                'status'      => 'in_progress',
                'draft_document_id' => $contract->execution_draft_id,
            ]);

            $steps = $workflow->steps->sortBy('order_index')->values();

            $startStep = !$restartApproved && $workflow->resubmit_mode === 'resume_at_rejected' && $lastInstance->current_step_id
                ? $steps->firstWhere('id', $lastInstance->current_step_id)
                : $steps->first();

            // If the rejected step was removed from the workflow since
            // (edited in the builder), fall back to restarting at step 1
            // rather than erroring the resubmission.
            $startStep = $startStep ?? $steps->first();

            if ($startStep) {
                $this->enterStep($newInstance, $startStep);
            }

            return $newInstance->refresh();
        });
    }

    /**
     * Record a decision (approve/reject) on one task. $actingUserId must
     * currently hold the task's role — checked live against auth-module
     * (so a delegation granted or revoked moments ago takes effect
     * immediately, per Option C) — or the decision is rejected with a 403.
     */
    public function decide(ApprovalTask $task, int $actingUserId, string $decision, ?string $comment): ApprovalTask
    {
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new HttpResponseException(response()->json(['message' => 'Invalid decision.'], 422));
        }

        if ($task->isOnHold()) {
            $this->reconcileTaskIfOnHold($task);
            $task->refresh();
        }

        if (!$task->isPending()) {
            throw new HttpResponseException(response()->json(['message' => 'This task has already been actioned or is not awaiting action.'], 409));
        }

        $holderInfo = $this->findHolderInfoForTask($task, $actingUserId);
        if (!$holderInfo) {
            throw new HttpResponseException(response()->json([
                'message' => 'You do not currently hold the role required for this approval step.',
            ], 403));
        }

        return DB::transaction(function () use ($task, $actingUserId, $decision, $comment) {
            $instance = ApprovalInstance::lockForUpdate()->findOrFail($task->instance_id);
            $task = ApprovalTask::lockForUpdate()->findOrFail($task->getKey());
            abort_unless($instance->isInProgress() && $task->isPending(), 409, 'This approval task is no longer pending.');
            $task->update([
                'status'           => $decision,
                'acted_by_user_id' => $actingUserId,
                'acted_at'         => now(),
                'comment'          => $comment,
            ]);

            $instance = $task->instance()->with('workflow.steps.workflowStepRoles')->first();

            if ($decision === 'rejected') {
                $this->handleRejection($instance, $task);
            } else {
                $this->handleApproval($instance, $task);
            }

            return $task->refresh();
        });
    }

    public function canActOn(ApprovalTask $task, int $actor): bool
    {
        if (!$task->isPending() && !$task->isOnHold()) {
            return false;
        }

        return $this->findHolderInfoForTask($task, $actor, true) !== null;
    }

    /**
     * Option C: Re-evaluate any on_hold tasks in an active instance so that
     * adding a role holder, creating a proxy delegation, or configuring a
     * role fallback automatically resumes stuck contracts to 'pending'.
     */
    public function reconcileOnHoldTasks(ApprovalInstance $instance): int
    {
        if (!$instance->isInProgress()) {
            return 0;
        }

        $resumed = 0;
        $onHoldTasks = $instance->tasks()->where('status', 'on_hold')->get();
        foreach ($onHoldTasks as $task) {
            if ($this->reconcileTaskIfOnHold($task)) {
                $resumed++;
            }
        }

        return $resumed;
    }

    public function reconcileTaskIfOnHold(ApprovalTask $task): bool
    {
        if (!$task->isOnHold()) {
            return false;
        }

        if ($task->assigned_override_user_id !== null) {
            $task->update(['status' => 'pending']);
            return true;
        }

        $resolved = $this->resolveEffectiveHolders((int) $task->auth_role_id);
        if (!empty($resolved['holders'])) {
            $task->update(['status' => 'pending']);
            return true;
        }

        return false;
    }

    /**
     * Option E: Allow contract creator/staff/manager to escalate a pending
     * or on_hold task when the assigned manager is unavailable.
     */
    public function escalateTask(ApprovalTask $task, int $actorId, string $reason, string $actorRole = ''): ApprovalTask
    {
        $instance = $task->instance;
        if (!$instance || !$instance->isInProgress() || (!in_array($task->status, ['pending', 'on_hold'], true))) {
            throw new HttpResponseException(response()->json([
                'message' => 'Only active pending or on-hold tasks can be escalated.',
            ], 409));
        }

        $old = [
            'status' => $task->status,
            'escalated_at' => $task->escalated_at?->toIso8601String(),
        ];

        $task->update([
            'escalated_at' => now(),
            'escalated_by' => $actorId,
            'escalation_reason' => $reason,
        ]);

        $contract = Contract::find($instance->contract_id);
        $this->auditLogService->log(
            'approval_task_escalated',
            'ApprovalTask',
            $task->id,
            $actorId,
            $old,
            [
                'contract_id' => $instance->contract_id,
                'auth_role_id' => $task->auth_role_id,
                'reason' => $reason,
                'actor_role' => $actorRole !== '' ? $actorRole : null,
            ]
        );

        try {
            $this->notificationService->push(
                (int) $instance->contract_id,
                'approval_task_escalated',
                sprintf(
                    '%s approval step was escalated for missing/unavailable reviewer: %s',
                    NotificationService::contractLabel($contract, (int) $instance->contract_id),
                    $reason
                ),
                'Admin,Super Admin'
            );
        } catch (\Exception $e) {
            Log::warning('Failed to push escalation notification: ' . $e->getMessage());
        }

        return $task->refresh();
    }

    /**
     * Option A: Assign a one-time backup user for a single stuck task
     * without changing any workflow template or global role membership.
     */
    public function reassignTask(ApprovalTask $task, int $targetUserId, int $adminId, string $reason, string $actorRole = ''): ApprovalTask
    {
        $instance = $task->instance;
        if (!$instance || !$instance->isInProgress() || (!in_array($task->status, ['pending', 'on_hold'], true))) {
            throw new HttpResponseException(response()->json([
                'message' => 'Only active pending or on-hold tasks can be reassigned.',
            ], 409));
        }

        $contract = Contract::find($instance->contract_id);
        if (
            config('services.features.enforce_sod')
            && $contract?->created_by !== null
            && (int) $contract->created_by === $targetUserId
        ) {
            throw new HttpResponseException(response()->json([
                'message' => 'Separation of Duties prevents assigning the contract creator as backup approver.',
            ], 422));
        }

        $old = [
            'status' => $task->status,
            'assigned_override_user_id' => $task->assigned_override_user_id,
        ];

        $task->update([
            'assigned_override_user_id' => $targetUserId,
            'override_reason' => $reason,
            'status' => 'pending',
        ]);

        $this->auditLogService->log(
            'approval_task_reassigned',
            'ApprovalTask',
            $task->id,
            $adminId,
            $old,
            [
                'contract_id' => $instance->contract_id,
                'status' => 'pending',
                'assigned_override_user_id' => $targetUserId,
                'reason' => $reason,
                'actor_role' => $actorRole !== '' ? $actorRole : null,
            ]
        );

        try {
            $this->notificationService->push(
                (int) $instance->contract_id,
                'approval_task_reassigned',
                sprintf(
                    'You have been assigned as backup reviewer for %s (%s).',
                    NotificationService::contractLabel($contract, (int) $instance->contract_id),
                    $reason
                ),
                'Admin,Manager,Sales,Employee',
                $targetUserId
            );
        } catch (\Exception $e) {
            Log::warning('Failed to push reassignment notification: ' . $e->getMessage());
        }

        return $task->refresh();
    }

    /**
     * Option A + E: Direct Admin / Super Admin / CEO override decision on an
     * on_hold or escalated/pending task with mandatory justification remark.
     */
    public function adminOverrideDecision(ApprovalTask $task, int $adminId, string $decision, string $reason, string $actorRole = ''): ApprovalTask
    {
        if (!in_array($decision, ['approved', 'rejected'], true)) {
            throw new HttpResponseException(response()->json(['message' => 'Invalid decision.'], 422));
        }

        $instance = $task->instance;
        if (!$instance || !$instance->isInProgress() || (!in_array($task->status, ['pending', 'on_hold'], true))) {
            throw new HttpResponseException(response()->json([
                'message' => 'This approval task is no longer active.',
            ], 409));
        }

        $oldStatus = $task->status;

        $contract = Contract::find($instance->contract_id);
        if (
            config('services.features.enforce_sod')
            && $contract?->created_by !== null
            && (int) $contract->created_by === $adminId
        ) {
            throw new HttpResponseException(response()->json([
                'message' => 'You cannot override an approval task on a contract you created.',
            ], 403));
        }

        $updated = DB::transaction(function () use ($task, $adminId, $decision, $reason) {
            $lockedInstance = ApprovalInstance::lockForUpdate()->findOrFail($task->instance_id);
            $lockedTask = ApprovalTask::lockForUpdate()->findOrFail($task->getKey());
            abort_unless(
                $lockedInstance->isInProgress() && in_array($lockedTask->status, ['pending', 'on_hold'], true),
                409,
                'This approval task is no longer active.'
            );

            $lockedTask->update([
                'status'           => $decision,
                'acted_by_user_id' => $adminId,
                'acted_at'         => now(),
                'override_reason'  => $reason,
                'comment'          => $reason,
            ]);

            $lockedInstance = $lockedTask->instance()->with('workflow.steps.workflowStepRoles')->first();

            if ($decision === 'rejected') {
                $this->handleRejection($lockedInstance, $lockedTask);
            } else {
                $this->handleApproval($lockedInstance, $lockedTask);
            }

            return $lockedTask->refresh();
        });

        $this->auditLogService->log(
            'approval_task_admin_override',
            'ApprovalTask',
            $updated->id,
            $adminId,
            ['status' => $oldStatus],
            [
                'contract_id' => $instance->contract_id,
                'decision' => $decision,
                'reason' => $reason,
                'actor_role' => $actorRole !== '' ? $actorRole : null,
            ]
        );

        return $updated;
    }

    /**
     * Option G: List all currently stuck tasks (on_hold, explicitly escalated,
     * or pending past $staleHours) across active workflow instances.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listStuckTasks(int $staleHours = 48): array
    {
        $cutoff = now()->subHours(max(1, $staleHours));

        $tasks = ApprovalTask::with(['instance', 'step.workflowStepRoles'])
            ->whereIn('status', ['on_hold', 'pending'])
            ->whereHas('instance', fn ($q) => $q->where('status', 'in_progress'))
            ->where(function ($q) use ($cutoff) {
                $q->where('status', 'on_hold')
                    ->orWhereNotNull('escalated_at')
                    ->orWhere('created_at', '<=', $cutoff);
            })
            ->orderByDesc('escalated_at')
            ->orderBy('created_at')
            ->get();

        if ($tasks->isEmpty()) {
            return [];
        }

        $contractIds = $tasks->pluck('instance.contract_id')->filter()->unique()->values()->all();
        $contracts = Contract::whereIn('contract_id', $contractIds)->get()->keyBy('contract_id');

        return $tasks->map(function (ApprovalTask $task) use ($contracts, $cutoff) {
            $instance = $task->instance;
            $contract = $contracts->get($instance->contract_id);
            $stepRole = $task->step?->workflowStepRoles?->firstWhere('auth_role_id', $task->auth_role_id);

            $stuckReason = $task->status === 'on_hold'
                ? 'empty_role'
                : ($task->escalated_at !== null ? 'escalated' : 'stale');

            return [
                'task_id' => $task->id,
                'instance_id' => $instance->id,
                'contract_id' => $contract?->contract_code ?? (string) $instance->contract_id,
                'contract_db_id' => (int) $instance->contract_id,
                'contract_type_id' => $contract?->category_id ? (int) $contract->category_id : null,
                'bp_name' => $contract?->bp_name ?? "Contract #{$instance->contract_id}",
                'auth_role_id' => (int) $task->auth_role_id,
                'role_name' => $stepRole?->role_name_snapshot ?? "Role #{$task->auth_role_id}",
                'status' => $task->status,
                'stuck_reason' => $stuckReason,
                'waiting_hours' => (int) $task->created_at?->diffInHours(now()),
                'is_stale' => $task->created_at ? $task->created_at->lessThanOrEqualTo($cutoff) : false,
                'assigned_override_user_id' => $task->assigned_override_user_id,
                'override_reason' => $task->override_reason,
                'escalated_at' => $task->escalated_at?->toIso8601String(),
                'escalation_reason' => $task->escalation_reason,
                'created_at' => $task->created_at?->toIso8601String(),
            ];
        })->values()->all();
    }

    /**
     * List unfinished contracts in $contractTypeId eligible for workflow restart
     * (in_progress, revisions_required, or legacy Pending), plus count of already
     * approved/completed contracts that remain untouched.
     *
     * @return array{contracts: array<int, array<string, mixed>>, approved_or_completed_count: int}
     */
    public function listAffectedContractsForType(int $contractTypeId): array
    {
        $contracts = Contract::with([
            'approvalStatus',
            'approvalInstances' => fn ($q) => $q->orderByDesc('run_number'),
            'approvalInstances.currentStep.workflowStepRoles',
            'approvalInstances.tasks',
        ])
            ->where('category_id', $contractTypeId)
            ->orderByDesc('contract_id')
            ->get();

        $affected = [];
        $completedCount = 0;

        foreach ($contracts as $contract) {
            if ($this->isContractRestartable($contract)) {
                $latest = $contract->approvalInstances->first();
                $currentRoles = $latest?->currentStep?->workflowStepRoles
                    ?->pluck('role_name_snapshot')
                    ->filter()
                    ->values()
                    ->all() ?? [];
                if (empty($currentRoles) && !$latest) {
                    $currentRoles = ['Manager'];
                }

                $affected[] = [
                    'contract_db_id' => (int) $contract->contract_id,
                    'contract_id' => $contract->contract_code ?? (string) $contract->contract_id,
                    'bp_name' => $contract->bp_name ?? "Contract #{$contract->contract_id}",
                    'instance_status' => $latest?->status ?? 'legacy_pending',
                    'run_number' => (int) ($latest?->run_number ?? 0),
                    'current_step_roles' => $currentRoles,
                    'workflow_id' => $latest?->workflow_id,
                    'created_at' => $contract->created_at?->toIso8601String(),
                ];
            } else {
                $completedCount++;
            }
        }

        return [
            'contracts' => $affected,
            'approved_or_completed_count' => $completedCount,
        ];
    }

    /**
     * Supersede an unfinished approval run (or start run #1 on a legacy pending
     * contract) and restart from Step 1 of $workflow with mandatory audit reason.
     */
    public function restartContractOnWorkflow(
        Contract $contract,
        Workflow $workflow,
        int $actorId,
        string $reason,
        string $actorRole = ''
    ): ApprovalInstance {
        $workflow->loadMissing(['steps.workflowStepRoles']);

        if (!$workflow->isActive() || (int) $workflow->contract_type_id !== (int) $contract->category_id) {
            throw new HttpResponseException(response()->json([
                'message' => 'Contract can only restart onto an active workflow for its contract type.',
            ], 422));
        }

        $pendingStatusId = ContractApprovalStatus::where('status_name', 'Pending')->value('approval_status_id');
        $oldSnapshot = [];

        $newInstance = DB::transaction(function () use ($contract, $workflow, $reason, $pendingStatusId, &$oldSnapshot) {
            $lockedContract = Contract::with('approvalStatus')->lockForUpdate()->findOrFail($contract->contract_id);
            if (!$this->isContractRestartable($lockedContract)) {
                throw new HttpResponseException(response()->json([
                    'message' => 'Already approved contracts cannot be restarted.',
                ], 409));
            }

            $lastInstance = ApprovalInstance::where('contract_id', $lockedContract->contract_id)
                ->orderByDesc('run_number')
                ->lockForUpdate()
                ->first();

            $oldSnapshot = [
                'previous_instance_id' => $lastInstance?->id,
                'previous_workflow_id' => $lastInstance?->workflow_id,
                'previous_run_number'  => $lastInstance?->run_number,
                'previous_status'      => $lastInstance?->status,
            ];

            if ($lastInstance) {
                ApprovalTask::where('instance_id', $lastInstance->id)
                    ->whereIn('status', ['pending', 'on_hold'])
                    ->update([
                        'status'  => 'canceled',
                        'comment' => "Workflow restarted: {$reason}",
                    ]);

                $lastInstance->update([
                    'status'         => 'superseded',
                    'restart_reason' => $reason,
                ]);
            }

            $contractUpdates = [
                'notify_manager_count' => 0,
                'rejection_reason'     => null,
            ];
            if ($pendingStatusId !== null) {
                $contractUpdates['approval_status_id'] = $pendingStatusId;
            }
            $lockedContract->update($contractUpdates);

            $freshInstance = ApprovalInstance::create([
                'contract_id'       => $lockedContract->contract_id,
                'workflow_id'       => $workflow->id,
                'run_number'        => ($lastInstance?->run_number ?? 0) + 1,
                'status'            => 'in_progress',
                'restart_reason'    => $reason,
                'draft_document_id' => $lockedContract->execution_draft_id,
            ]);

            $firstStep = $workflow->steps->sortBy('order_index')->first();
            if ($firstStep) {
                $this->enterStep($freshInstance, $firstStep);
            }

            return $freshInstance->refresh();
        });

        $this->auditLogService->log(
            'approval_instance_restarted',
            'ApprovalInstance',
            $newInstance->id,
            $actorId,
            $oldSnapshot,
            [
                'contract_id' => $contract->contract_id,
                'workflow_id' => $workflow->id,
                'run_number'  => $newInstance->run_number,
                'reason'      => $reason,
                'actor_role'  => $actorRole !== '' ? $actorRole : null,
            ]
        );

        try {
            $stepRoles = $workflow->steps->sortBy('order_index')->first()?->workflowStepRoles
                ?->pluck('role_name_snapshot')
                ->filter()
                ->implode(',');

            $this->notificationService->push(
                (int) $contract->contract_id,
                'approval_workflow_restarted',
                sprintf(
                    'Approval workflow for %s was restarted on "%s" (Run #%d): %s',
                    NotificationService::contractLabel($contract),
                    $workflow->name,
                    $newInstance->run_number,
                    $reason
                ),
                $stepRoles ?: 'Admin,Manager',
                $contract->created_by ? (int) $contract->created_by : null
            );
        } catch (\Throwable $e) {
            Log::warning('Failed to push workflow restart notification: ' . $e->getMessage());
        }

        return $newInstance;
    }

    /**
     * Restart either all unfinished contracts of $workflow's type or a specific
     * admin-picked subset after a workflow edit/activation.
     *
     * @param  array<int, int|string>  $contractIds
     * @return array<int, array<string, mixed>>
     */
    public function restartContractsForWorkflow(
        Workflow $workflow,
        string $scope,
        array $contractIds,
        int $actorId,
        string $reason,
        string $actorRole = ''
    ): array {
        if ($scope === 'none' || !$workflow->isActive()) {
            return [];
        }

        $candidates = Contract::with([
            'approvalStatus',
            'approvalInstances' => fn ($q) => $q->orderByDesc('run_number'),
        ])
            ->where('category_id', $workflow->contract_type_id)
            ->get()
            ->filter(fn (Contract $c) => $this->isContractRestartable($c))
            ->values();

        if ($scope === 'selected_contracts') {
            $wanted = collect($contractIds)->map(fn ($v) => (string) $v)->filter()->values();
            $targets = $candidates->filter(function (Contract $c) use ($wanted) {
                return $wanted->contains((string) $c->contract_id)
                    || ($c->contract_code && $wanted->contains((string) $c->contract_code));
            })->values();

            if ($targets->count() !== $wanted->unique()->count()) {
                throw new HttpResponseException(response()->json([
                    'message' => 'One or more selected contracts are not eligible to restart under this contract type.',
                ], 422));
            }
        } else {
            $targets = $candidates;
        }

        $restarted = [];
        foreach ($targets as $contract) {
            $newInstance = $this->restartContractOnWorkflow($contract, $workflow, $actorId, $reason, $actorRole);
            $restarted[] = [
                'contract_id'    => $contract->contract_code ?? (string) $contract->contract_id,
                'contract_db_id' => (int) $contract->contract_id,
                'run_number'     => (int) $newInstance->run_number,
                'instance_id'    => (int) $newInstance->id,
            ];
        }

        return $restarted;
    }

    /**
     * Cancel pending/on-hold workflow tasks and mark awaiting approval instances
     * as superseded for a deactivated/archived contract type so existing ongoing
     * contracts fall back cleanly to default Manager approval.
     *
     * @return int Number of superseded approval instances.
     */
    public function fallbackTypeContractsToManager(int $contractTypeId, string $reason): int
    {
        $contractIds = Contract::where('category_id', $contractTypeId)
            ->pluck('contract_id')
            ->all();

        if (empty($contractIds)) {
            return 0;
        }

        $instances = ApprovalInstance::whereIn('contract_id', $contractIds)
            ->awaitingOutcome()
            ->lockForUpdate()
            ->get();

        if ($instances->isEmpty()) {
            return 0;
        }

        $instanceIds = $instances->pluck('id')->all();

        ApprovalTask::whereIn('instance_id', $instanceIds)
            ->whereIn('status', ['pending', 'on_hold'])
            ->update([
                'status'  => 'canceled',
                'comment' => "Workflow archived — fell back to Manager approval: {$reason}",
            ]);

        ApprovalInstance::whereIn('id', $instanceIds)->update([
            'status'         => 'superseded',
            'restart_reason' => "Workflow archived — fell back to Manager approval: {$reason}",
        ]);

        // Ensure affected contracts remain visible as Pending for default Manager approval
        // if they were paused in revisions_required without an approved timestamp.
        $pendingId = ContractApprovalStatus::where('status_name', 'Pending')->value('approval_status_id');
        if ($pendingId !== null) {
            Contract::whereIn('contract_id', $instances->pluck('contract_id')->all())
                ->whereNull('internal_approved_at')
                ->where('approval_status_id', '!=', ContractApprovalStatus::where('status_name', 'Approved')->value('approval_status_id'))
                ->update(['notify_manager_count' => 0]);
        }

        return $instances->count();
    }

    private function isContractRestartable(Contract $contract): bool
    {
        if ($contract->internal_approved_at !== null || $contract->approvalStatus?->status_name === 'Approved') {
            return false;
        }

        $latest = $contract->approvalInstances->first();
        if ($latest) {
            return in_array($latest->status, ['in_progress', 'revisions_required'], true);
        }

        return ($contract->approvalStatus?->status_name ?? 'Pending') === 'Pending';
    }

    // ── Internal step/task mechanics ───────────────────────────────────

    /**
     * Creates the task(s) for entering $step within $instance: one task
     * per workflowStepRole (so a sequential step gets exactly one, a
     * parallel step gets one per attached role). Each task that resolves
     * to zero active holders is created directly as 'on_hold' and
     * triggers the automatic admin notification (decision #4/#12).
     */
    private function enterStep(ApprovalInstance $instance, WorkflowStep $step): void
    {
        $instance->update(['current_step_id' => $step->id]);

        // Phase 7 (decision #13): each new step gets a fresh nudge
        // allowance — a user who nudged step 1 twice must still be able to
        // nudge step 2's (different) role. Runs at creation/resubmission
        // too, which is equally correct (fresh run = fresh allowance).
        // NOTE: the column keeps its legacy `notify_manager_count` name;
        // renaming it would churn 6+ references for zero behavior gain.
        Contract::where('contract_id', $instance->contract_id)
            ->update(['notify_manager_count' => 0]);

        foreach ($step->workflowStepRoles as $stepRole) {
            $resolved = $this->resolveEffectiveHolders((int) $stepRole->auth_role_id);
            $holders = $resolved['holders'];

            $task = ApprovalTask::create([
                'instance_id'  => $instance->id,
                'step_id'      => $step->id,
                'auth_role_id' => $stepRole->auth_role_id,
                'status'       => empty($holders) ? 'on_hold' : 'pending',
                'assigned_override_user_id' => $resolved['fallback_user_id'],
                'override_reason' => $resolved['fallback_reason'],
            ]);

            if (empty($holders)) {
                $this->notifyAdminOfEmptyRole($instance, $stepRole->role_name_snapshot, $task);
            }
        }
    }

    private function handleApproval(ApprovalInstance $instance, ApprovalTask $task): void
    {
        $step = $task->step;
        $siblingTasks = ApprovalTask::where('instance_id', $instance->id)
            ->where('step_id', $step->id)
            ->get();

        $stillPending = $siblingTasks->contains(fn ($t) => in_array($t->status, ['pending', 'on_hold']));
        if ($stillPending) {
            // Parallel step, not everyone has acted yet — wait.
            return;
        }

        // Every sibling task at this step is approved (none rejected, or
        // handleRejection() would already have short-circuited the step).
        $this->advanceToNextStep($instance, $step);
    }

    private function advanceToNextStep(ApprovalInstance $instance, WorkflowStep $completedStep): void
    {
        $workflow = $instance->workflow()->with('steps.workflowStepRoles')->first();
        $steps = $workflow->steps->sortBy('order_index')->values();
        $currentIndex = $steps->search(fn ($s) => $s->id === $completedStep->id);
        $nextStep = $currentIndex !== false ? $steps->get($currentIndex + 1) : null;

        if ($nextStep) {
            $this->enterStep($instance, $nextStep);
            return;
        }

        // No more steps — the chain is fully approved.
        $instance->update(['status' => 'approved', 'current_step_id' => null]);
        $this->applyContractOutcome($instance, 'Approved');
    }

    /**
     * Spec 5.4: a rejection at a parallel step fails the WHOLE step
     * immediately — sibling tasks that haven't acted yet are canceled
     * (not rejected), and the instance moves to revisions_required.
     */
    private function handleRejection(ApprovalInstance $instance, ApprovalTask $rejectedTask): void
    {
        ApprovalTask::where('instance_id', $instance->id)
            ->where('step_id', $rejectedTask->step_id)
            ->whereIn('status', ['pending', 'on_hold'])
            ->update(['status' => 'canceled']);

        $instance->update(['status' => 'revisions_required']);
        $this->applyContractOutcome($instance, 'Rejected', $rejectedTask->comment);
    }

    private function applyContractOutcome(ApprovalInstance $instance, string $outcome, ?string $rejectionReason = null): void
    {
        $contract = Contract::find($instance->contract_id);
        if (!$contract) {
            return;
        }

        $statusRow = ContractApprovalStatus::firstOrCreate(['status_name' => $outcome]);

        $updates = ['approval_status_id' => $statusRow->approval_status_id];
        $usesExecution = $contract->execution_required || ($outcome === 'Approved' && !$contract->workflow_status_id);
        if ($usesExecution) {
            $updates['execution_required'] = true;
            $updates['workflow_status_id'] = $outcome === 'Approved'
                ? \App\Models\ContractStatus::where('status_name', 'SBSI Review')->value('status_id') : null;
            $updates['rejection_reason'] = null;
            $updates['internal_approved_at'] = $outcome === 'Approved' ? now() : null;
        }
        if ($outcome === 'Rejected') {
            $updates['rejection_reason'] = $rejectionReason;
            $updates['notify_manager_count'] = 0;
        }

        $contract->update($updates);
        if ($usesExecution) {
            \App\Jobs\SyncContractToMeilisearch::dispatch((int) $contract->getKey())->afterCommit();
        }

        if (!empty($contract->prs_activity_id) && in_array($outcome, ['Approved', 'Rejected'], true)) {
            \App\Jobs\NotifyPrsOfContractUpdateJob::dispatch(
                (int) $contract->prs_activity_id,
                (int) $contract->contract_id,
                $outcome,
                $outcome === 'Approved' ? 'Won' : 'Loss'
            )->afterCommit();
        }

        if ($outcome === 'Approved') {
            \App\Jobs\NotifyTsOfContractUpdateJob::dispatch(
                (int) $contract->contract_id,
                'contract.approved'
            )->afterCommit();
        }
    }

    /**
     * Resolve active holders for $authRoleId, falling back to an active
     * RoleFallbackRule (Option F) when primary + live delegated holders
     * are empty.
     *
     * @return array{holders: array<int, array<string, mixed>>, fallback_user_id: ?int, fallback_reason: ?string}
     */
    private function resolveEffectiveHolders(int $authRoleId, bool $useCache = false): array
    {
        $holders = $this->roleProxy->activeHoldersOf($authRoleId, $useCache);
        if (!empty($holders)) {
            return ['holders' => $holders, 'fallback_user_id' => null, 'fallback_reason' => null];
        }

        $rule = RoleFallbackRule::where('auth_role_id', $authRoleId)
            ->where('is_active', true)
            ->first();

        if (!$rule) {
            return ['holders' => [], 'fallback_user_id' => null, 'fallback_reason' => null];
        }

        if ($rule->fallback_user_id) {
            $label = $rule->fallback_user_name ?: "User #{$rule->fallback_user_id}";
            return [
                'holders' => [['id' => $rule->fallback_user_id]],
                'fallback_user_id' => (int) $rule->fallback_user_id,
                'fallback_reason' => "Auto-routed via fallback backup user ({$label})",
            ];
        }

        if ($rule->fallback_role_id) {
            $fallbackHolders = $this->roleProxy->activeHoldersOf((int) $rule->fallback_role_id, $useCache);
            if (!empty($fallbackHolders)) {
                $roleLabel = $rule->fallback_role_name ?: "Role #{$rule->fallback_role_id}";
                return [
                    'holders' => $fallbackHolders,
                    'fallback_user_id' => null,
                    'fallback_reason' => "Auto-routed via fallback role ({$roleLabel})",
                ];
            }
        }

        return ['holders' => [], 'fallback_user_id' => null, 'fallback_reason' => null];
    }

    /**
     * Confirms $actingUserId can act on $task via:
     *   1. One-time task reassignment / fallback backup user (assigned_override_user_id)
     *   2. Primary role assignment or live delegation (auth-module)
     *   3. Active RoleFallbackRule fallback role when primary role has 0 holders.
     */
    private function findHolderInfoForTask(ApprovalTask $task, int $actingUserId, bool $useCache = false): ?array
    {
        if ($task->assigned_override_user_id !== null && (int) $task->assigned_override_user_id === $actingUserId) {
            return ['id' => $actingUserId, 'via_override' => true];
        }

        $resolved = $this->resolveEffectiveHolders((int) $task->auth_role_id, $useCache);
        foreach ($resolved['holders'] as $holder) {
            if ((int) ($holder['id'] ?? 0) === $actingUserId) {
                return $holder;
            }
        }

        return null;
    }

    private function notifyAdminOfEmptyRole(ApprovalInstance $instance, string $roleName, ApprovalTask $task): void
    {
        try {
            $contract = Contract::find($instance->contract_id);
            $message = sprintf(
                '%s is on hold: no active user currently holds the "%s" role required at this approval step.',
                NotificationService::contractLabel($contract, (int) $instance->contract_id),
                $roleName
            );

            $this->notificationService->push(
                (int) $instance->contract_id,
                'approval_role_empty',
                $message,
                'Admin'
            );
        } catch (\Exception $e) {
            Log::error('Failed to push empty-role admin notification: ' . $e->getMessage());
        }
    }
}
