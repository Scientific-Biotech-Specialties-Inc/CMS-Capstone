<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Actions\Contracts\ApplyExecutionAction;
use App\Http\Requests\ContractExecutionRequest;
use App\Jobs\SyncContractToMeilisearch;
use App\Jobs\NotifyExecutionReviewers;
use App\Models\Contract;
use App\Models\ContractExecutionEvent;
use App\Models\ApprovalTask;
use App\Models\Document;
use App\Policies\ContractExecutionPolicy;
use App\Services\ApprovalEngineService;
use App\Services\AuthService;
use App\Services\RealtimeEventPublisher;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Throwable;

final class ContractExecutionController extends Controller
{
    public function show(Request $request, string $id, ApplyExecutionAction $action, ContractExecutionPolicy $policy, ApprovalEngineService $approval, AuthService $auth): JsonResponse
    {
        $contract = $this->contract($request, $id, $policy, true);
        $action->autoHeal($contract);
        $stage = $contract->workflowStatus?->status_name;
        $isApproved = $contract->approvalStatus?->status_name === 'Approved';
        $expiredLocked = $contract->isExpiredReadOnly();
        $canAdvance = $isApproved && !$expiredLocked && isset(ApplyExecutionAction::NEXT[$stage]);
        $owner = $policy->owns($request, $contract);
        $canSubmit = $canAdvance && $policy->canSubmit($request, $contract);
        $reviewers = $canAdvance ? $action->reviewers($contract) : [];
        $reviewer = $canAdvance && $policy->canConfirm($request, $reviewers, $stage);
        $canManage = $policy->canManageRevision($request, $contract);
        $canSeeHistory = $canManage || $reviewer
            || in_array($request->input('auth_role'), ['Admin', 'Super Admin'], true)
            || in_array('cms.audit.view', $request->input('auth_permissions', []), true)
            || ($contract->execution_required && $this->hasApprovalAssignment($contract, (int) $request->input('auth_id'), $approval));
        $paused = $contract->revision_paused_at !== null;
        $pending = $canAdvance ? $contract->executionEvents()->where('state', 'pending')->first() : null;
        $enforceSod = (bool) config('services.features.enforce_sod');
        $actor = (int) $request->input('auth_id');
        $selfSubmitted = $pending && (int) $pending->submitted_by === $actor;
        $canConfirmDecision = $reviewer && (!$enforceSod || $policy->hasBypass($request) || (!$owner && !$selfSubmitted));
        $historyEvents = $canSeeHistory && ($isApproved || $contract->execution_required)
            ? $contract->executionEvents()->latest('id')->limit(100)->get()
            : collect();
        $docsById = $this->loadEventDocuments($contract, $pending, $historyEvents);

        $pendingDetails = null;
        if ($pending && $canSeeHistory) {
            $pendingDetails = $this->event($pending, $contract, $docsById);
            $submitter = $auth->getUsersBatch([(int) $pending->submitted_by])[0] ?? [];
            $pendingDetails['submitted_by_name'] = trim(($submitter['first_name'] ?? '').' '.($submitter['last_name'] ?? '')) ?: null;
            $pendingDetails['reviewer_roles'] = $policy->reviewerRoleNames($reviewers, $stage);
        }

        return response()->json(['data' => [
            'enabled' => $isApproved || $contract->execution_required,
            'stage' => $stage,
            'paused' => $paused,
            'expired_locked' => $expiredLocked,
            'draft_document_id' => $contract->execution_draft_id,
            'signed_document_id' => $contract->signed_document_id,
            'notarized_document_id' => $contract->notarized_document_id,
            'pending' => $pendingDetails,
            'awaiting_confirmation' => $pending !== null,
            'history' => $historyEvents->map(fn (ContractExecutionEvent $item): array => $this->event($item, $contract, $docsById))->values(),
            'allowed' => [
                'submit' => !$expiredLocked && $canAdvance && !$paused && !$pending && $canSubmit,
                'confirm' => !$expiredLocked && $canAdvance && !$paused && $pending && $canConfirmDecision,
                'pause' => !$expiredLocked && $canAdvance && !$paused && !$contract->signed_document_id && $canManage,
                'resume' => !$expiredLocked && $paused && $canManage,
                'revise' => !$expiredLocked && $paused && $canSubmit,
                'auto_confirm' => $policy->hasBypass($request) && ($stage !== 'For Signing' || $reviewer),
            ],
        ]]);
    }

    public function store(ContractExecutionRequest $request, string $id, ApplyExecutionAction $action, ContractExecutionPolicy $policy): JsonResponse
    {
        $contract = $this->contract($request, $id, $policy);
        if ($contract->isExpiredReadOnly()) {
            return response()->json([
                'message' => Contract::EXPIRED_READONLY_MESSAGE,
            ], 422);
        }
        $event = $action->handle($contract, $request, $request->validated());
        if ($event->wasRecentlyCreated && $event->state === 'pending') {
            try {
                NotifyExecutionReviewers::dispatch((int) $event->getKey())->afterCommit();
            } catch (Throwable $e) {
                Log::warning('Execution reviewer notification failed after commit', [
                    'contract_id' => $contract->getKey(),
                    'event_id' => $event->getKey(),
                    'error' => $e->getMessage(),
                ]);
            }
        }
        try {
            SyncContractToMeilisearch::dispatch((int) $contract->getKey());
        } catch (Throwable $e) {
            Log::warning('Meilisearch sync dispatch failed after execution update', [
                'contract_id' => $contract->getKey(),
                'error' => $e->getMessage(),
            ]);
        }

        app(RealtimeEventPublisher::class)->publish(
            'execution',
            (string) $event->action,
            $event->getKey(),
            $contract->getKey(),
            $request->input('auth_id') ? (int) $request->input('auth_id') : null
        );

        return response()->json(['data' => $this->event($event, $contract)]);
    }

    private function contract(Request $request, string $id, ContractExecutionPolicy $policy, bool $allowUnassignedDraft = false): Contract
    {
        $contract = Contract::with(['workflowStatus', 'approvalStatus'])->where('contract_code', $id)
            ->orWhere('contract_id', ctype_digit($id) ? (int) $id : 0)->firstOrFail();
        $unassignedDraft = $allowUnassignedDraft
            && $contract->approvalStatus?->status_name === 'Draft'
            && ($contract->created_by === null || in_array($contract->source_system, ['PRS', 'SERMS'], true));
        abort_if(in_array($request->input('auth_role'), ['Sales', 'Employee'], true) && !$policy->owns($request, $contract) && !$unassignedDraft, 403);

        return $contract;
    }

    /**
     * @param Collection<int, ContractExecutionEvent> $history
     * @return Collection<string, Document>
     */
    private function loadEventDocuments(Contract $contract, ?ContractExecutionEvent $pending, Collection $history): Collection
    {
        $ids = collect([$contract->execution_draft_id, $pending?->document_id, $pending?->draft_document_id])
            ->merge($history->pluck('document_id'))
            ->merge($history->pluck('draft_document_id'))
            ->filter(fn ($value): bool => is_string($value) && $value !== '')
            ->unique()
            ->values()
            ->all();

        if ($ids === []) {
            return collect();
        }

        return Document::whereIn('_id', $ids)->get()->keyBy(fn (Document $doc): string => (string) $doc->getKey());
    }

    /**
     * @param Collection<string, Document> $docsById
     * @return array<string, mixed>
     */
    private function event(ContractExecutionEvent $event, ?Contract $contract = null, ?Collection $docsById = null): array
    {
        $payload = $event->only(['id', 'action', 'stage', 'state', 'draft_document_id', 'document_id',
            'submitted_by', 'decided_by', 'created_at', 'decided_at', 'reason']);

        $reviewDocId = $event->document_id ?: $event->draft_document_id ?: $contract?->execution_draft_id;
        $payload['review_document_id'] = $reviewDocId ?: null;

        if ($reviewDocId) {
            $doc = $docsById?->get((string) $reviewDocId) ?? Document::find((string) $reviewDocId);
            if ($doc) {
                $payload['document_name'] = $doc->file_name;
                $payload['document_type'] = $doc->file_type;
                $payload['document_size'] = $doc->file_size;
                $payload['document_category'] = $doc->doc_category;
            }
        }

        return $payload;
    }

    private function hasApprovalAssignment(Contract $contract, int $actor, ApprovalEngineService $approval): bool
    {
        $run = $contract->approvalInstances()->latest('run_number')->first();
        if (!$run) {
            return false;
        }

        return $run->tasks()->where('acted_by_user_id', $actor)->exists()
            || ($run->isInProgress() && $run->tasks()->where('step_id', $run->current_step_id)->where('status', 'pending')
                ->get()->contains(fn (ApprovalTask $task): bool => $approval->canActOn($task, $actor)));
    }
}
