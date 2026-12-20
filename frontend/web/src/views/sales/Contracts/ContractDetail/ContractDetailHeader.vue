<script setup lang="ts">
import { ArrowLeft, FileText, FilePenLine, Clock, AlertTriangle, Loader2, CheckCircle, CheckCircle2, XCircle, Workflow, Sparkles, Lock } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { approvalStatusBadge } from '@/types/contract'
import type { StoredContract } from '@/composables/useContractStore'
import type { RiskLevel } from '@/types/riskAssessment'
import type { ExecutionAction, ExecutionState } from '@/composables/useContractExecution'
import RiskFlagBadge from '@/components/shared/RiskFlagBadge.vue'
import ContractWorkflowStatusBadge from '@/components/shared/ContractWorkflowStatusBadge.vue'
import LockedStatusBadge from '@/components/shared/LockedStatusBadge.vue'
import SourceSystemBadge from '@/components/shared/SourceSystemBadge.vue'

const props = defineProps<{
  contract:  StoredContract
  days:      number
  isEditing: boolean
  saving?:   boolean
  disabled?: boolean
  actionInProgress?: boolean
  isManager?: boolean
  showRejectInput?: boolean
  rejectReasonValid?: boolean
  isSnapshot?: boolean
  riskLevel?: RiskLevel | null
  riskFindingsCount?: number
  approvalLocked?: boolean
  isRiskLoading?: boolean
  // Phase 7: generalized nudge label ("Notify Manager" legacy,
  // "Nudge {Role}" / "Nudge Current Step" engine-routed) + whether the
  // contract is engine-routed (relaxes the Pending-only visibility).
  nudgeLabel?: string
  isEngineRouted?: boolean
  hasActionableTask?: boolean
  canGenerateContract?: boolean
  canEditDraft?: boolean
  canSubmitDraft?: boolean
  amendmentLocked?: boolean
  expiredLocked?: boolean
  canRenewDraft?: boolean
  executionState?: ExecutionState | null
  executionSubmitLabel?: string
}>()

defineEmits<{ 
  back: []; edit: []; save: []; cancel: []; notifyStep: []; submitDraft: []; generateContract: []; renewDraft: [];
  approve: []; toggleReject: []; confirmReject: []; openHistory: []; openRiskAssessment: []; openWorkflowTracker: [];
  executionAction: [action: ExecutionAction]
}>()

function daysDisplay(days: number) {
  if (days < 0)   return { text: `Expired ${Math.abs(days)}d ago`, cls: 'bg-red-50 text-red-600 border-red-200',     icon: AlertTriangle }
  if (days <= 30) return { text: `${days} days left`,              cls: 'bg-amber-50 text-amber-600 border-amber-200', icon: Clock }
  return                 { text: `${days} days left`,              cls: 'bg-black/4 text-black/55 border-black/10',   icon: Clock }
}
</script>

<template>
  <div class="flex flex-col md:flex-row md:items-end justify-between gap-6">
    
    <div class="flex items-start gap-4 min-w-0 flex-1">
      <!-- Back button -->
      <button @click="$emit('back')"
        class="w-10 h-10 bg-white rounded-lg border border-black/10 flex items-center justify-center hover:bg-black/5 transition-colors shadow-sm shrink-0">
        <ArrowLeft class="w-5 h-5 text-brand-navy" />
      </button>

      <div class="min-w-0 flex-1">
        <div class="flex items-center gap-3 mb-1 min-w-0">
          <!-- Icon box -->
          <div class="p-2 bg-brand-navy/10 rounded-lg text-brand-navy flex items-center justify-center shrink-0">
            <FileText class="w-5 h-5" />
          </div>
          <!-- Title -->
          <h2 class="text-2xl font-bold text-black truncate" :title="contract.businessPartner">{{ contract.businessPartner }}</h2>
        </div>
        
        <!-- Subtitle -->
        <p class="text-black/60 text-sm flex items-center gap-2">
          {{ contract.category }} • <span class="text-[11px] font-bold tracking-wide text-black/40 uppercase">ID: {{ contract.id }}</span>
        </p>

        <!-- Badges -->
        <div class="flex flex-wrap gap-2 mt-3">
          <span class="px-3 py-1 text-xs font-semibold rounded-full border" :class="approvalStatusBadge[contract.approvalStatus]">
            {{ contract.approvalStatus }}
          </span>
          <ContractWorkflowStatusBadge
            :workflow-status="contract.workflowStatus"
            :approval-status="contract.approvalStatus"
            :has-pending-approval-workflow="contract.hasPendingApprovalWorkflow || isEngineRouted"
            :has-category-workflow="contract.hasCategoryWorkflow"
            size="md"
          />
          <span class="px-3 py-1 text-xs font-medium rounded-full border flex items-center gap-1.5"
            :class="daysDisplay(days).cls">
            <component :is="daysDisplay(days).icon" class="w-3.5 h-3.5" />
            {{ daysDisplay(days).text }}
          </span>
          <div v-if="isRiskLoading" class="h-6 w-28 bg-black/5 animate-pulse rounded-full border border-transparent"></div>
          <RiskFlagBadge
            v-else-if="riskLevel"
            :risk-level="riskLevel"
            :findings-count="riskFindingsCount ?? 0"
            size="md"
            @click="$emit('openRiskAssessment')"
          />
          <LockedStatusBadge v-if="approvalLocked" size="md" />
          <span
            v-if="expiredLocked"
            class="px-3 py-1 text-xs font-semibold rounded-full border border-red-200 bg-red-50 text-red-700 inline-flex items-center gap-1.5"
          >
            <Lock class="w-3.5 h-3.5" />
            Expired Read-Only
          </span>
          <SourceSystemBadge
            :source-system="contract.sourceSystem"
            :source-reference-id="contract.sourceReferenceId"
            size="md"
          />
        </div>
      </div>
    </div>

    <!-- Actions: two-row cluster. Top row = the primary decision
         (visible at first glance, right-aligned with the title);
         bottom row = quieter secondary tools. -->
    <div class="flex flex-col items-end gap-2.5 shrink-0">
      <!-- Edit Mode (Save/Cancel + Draft Generator) -->
      <template v-if="isEditing">
        <div class="flex flex-wrap items-center justify-end gap-3">
          <button v-if="contract.approvalStatus === 'Draft' && canGenerateContract && canEditDraft !== false" @click="$emit('generateContract')" :disabled="saving || actionInProgress"
            class="px-4 py-2.5 bg-white border border-brand-navy/30 text-brand-navy rounded-lg text-sm font-semibold flex items-center gap-2 hover:bg-brand-navy/5 transition-colors shadow-sm disabled:opacity-50 disabled:cursor-not-allowed">
            <Sparkles class="w-4 h-4 text-brand-navy" />
            Generate Contract
          </button>
          <button @click="$emit('cancel')" :disabled="actionInProgress"
            class="px-6 py-2.5 bg-white border border-black/15 text-black/60 rounded-lg text-sm font-medium hover:text-black hover:bg-black/5 transition-colors disabled:opacity-50 disabled:cursor-not-allowed">
            Cancel
          </button>
          <button @click="$emit('save')" :disabled="saving || disabled || actionInProgress"
            class="px-6 py-2.5 bg-brand-navy text-white rounded-lg text-sm font-medium flex items-center gap-2 hover:bg-brand-dark transition-colors shadow-sm disabled:opacity-50 disabled:cursor-not-allowed">
            <Loader2 v-if="saving" class="w-4 h-4 animate-spin" />
            {{ saving ? 'Saving…' : 'Save Changes' }}
          </button>
        </div>
      </template>

      <!-- View Mode -->
      <template v-else>
        <!-- Primary row: the approve/reject decision -->
        <div class="flex flex-wrap items-center justify-end gap-3">
          <!-- Draft Contract Actions: Edit Draft & Submit for Approval (Generate Contract lives inside Edit Draft) -->
          <template v-if="contract.approvalStatus === 'Draft' && !isSnapshot">
            <button v-if="canEditDraft !== false" @click="$emit('edit')" :disabled="actionInProgress"
              class="px-5 py-2.5 bg-white border border-black/15 text-black/75 rounded-lg text-sm font-semibold flex items-center gap-2 hover:text-black hover:bg-black/5 transition-colors shadow-sm disabled:opacity-50">
              <FilePenLine class="w-4 h-4 text-brand-blue" />
              Edit Draft
            </button>
            <Button v-if="canSubmitDraft !== false" @click="$emit('submitDraft')" :disabled="actionInProgress"
              class="h-11 px-7 text-[15px] bg-brand-navy hover:bg-brand-dark text-white font-semibold shadow-md">
              <CheckCircle class="w-5 h-5" /> Submit for Approval
            </Button>
            <span v-else
              class="rounded-full border border-slate-200 bg-slate-50 px-3.5 py-2 text-xs font-semibold text-slate-600">
              Awaiting Employee / Officer Submission
            </span>
          </template>

          <!-- Expired Contract: Read-Only, offer Renew as Draft -->
          <template v-if="expiredLocked && !isSnapshot">
            <Button
              v-if="canRenewDraft"
              @click="$emit('renewDraft')"
              class="h-10 px-5 text-sm bg-brand-navy hover:bg-brand-dark text-white font-semibold shadow-sm flex items-center gap-2"
            >
              <FilePenLine class="w-4 h-4" />
              Renew as Draft
            </Button>
          </template>

          <!-- Manager / Actionable Task: Approve / Reject -->
          <template v-if="!expiredLocked && contract.approvalStatus === 'Pending' && !isSnapshot && ((isManager && !isEngineRouted) || hasActionableTask)">
            <template v-if="!showRejectInput">
              <Button @click="$emit('toggleReject')" :disabled="actionInProgress" variant="outline"
                class="h-11 px-6 border-black/15 text-black/65 hover:text-red-600 hover:border-red-200 hover:bg-red-50 font-semibold">
                <XCircle class="w-4 h-4" /> Reject Contract
              </Button>
              <Button @click="$emit('approve')" :disabled="actionInProgress"
                class="h-11 px-7 text-[15px] bg-emerald-600 hover:bg-emerald-700 text-white font-semibold shadow-md">
                <CheckCircle class="w-5 h-5" /> Approve Contract
              </Button>
            </template>
            <template v-else>
              <Button variant="outline" @click="$emit('toggleReject')" :disabled="actionInProgress"
                class="h-11 px-6 border-black/15 text-black/60 hover:text-black hover:bg-black/5 font-semibold">
                Cancel Reject
              </Button>
              <Button @click="$emit('confirmReject')" :disabled="!rejectReasonValid || actionInProgress"
                class="h-11 px-7 text-[15px] bg-red-600 hover:bg-red-700 text-white font-semibold shadow-md">
                Confirm Reject
              </Button>
            </template>
          </template>

          <!-- Notify responsible role (Phase 7: manager-targeted legacy,
               role-aware "Nudge {Role}" for engine-routed contracts) -->
          <button v-if="!expiredLocked && !isManager && !hasActionableTask && !disabled && !isSnapshot && (contract.approvalStatus === 'Pending' || (isEngineRouted && !['Approved', 'Rejected', 'Draft'].includes(contract.approvalStatus)))" @click="$emit('notifyStep')"
            class="px-6 py-2.5 bg-white border border-brand-navy text-brand-navy rounded-lg text-sm font-semibold flex items-center gap-2 hover:bg-brand-navy/5 transition-colors shadow-sm">
            {{ nudgeLabel ?? 'Notify Manager' }}
          </button>

          <!-- Approved Contract Actions: Execution Status Update & Create Amendment -->
          <template v-if="!expiredLocked && !showRejectInput && !isSnapshot && contract.approvalStatus === 'Approved'">
            <!-- Confirm Pending Submission -->
            <template v-if="executionState?.allowed?.confirm">
              <Button @click="$emit('executionAction', 'confirm')" :disabled="actionInProgress"
                class="h-10 px-5 text-sm bg-emerald-600 hover:bg-emerald-700 text-white font-semibold shadow-sm flex items-center gap-1.5">
                <CheckCircle class="w-4 h-4" /> Confirm Submission
              </Button>
              <Button @click="$emit('executionAction', 'return')" :disabled="actionInProgress" variant="outline"
                class="h-10 px-4 text-sm border-black/15 text-black/65 hover:text-red-600 hover:border-red-200 hover:bg-red-50 font-semibold">
                Return Submission
              </Button>
            </template>

            <!-- Submit the current stage -->
            <template v-else-if="executionState?.allowed?.submit">
              <Button @click="$emit('executionAction', 'submit')" :disabled="actionInProgress"
                class="h-10 px-5 text-sm bg-brand-navy hover:bg-brand-dark text-white font-semibold shadow-sm flex items-center gap-1.5">
                <CheckCircle2 class="w-4 h-4 text-emerald-400" /> {{ executionSubmitLabel ?? 'Update Execution Status' }}
              </Button>
            </template>

            <!-- Resume / Revise when paused -->
            <template v-else-if="executionState?.allowed?.resume">
              <Button @click="$emit('executionAction', 'resume')" :disabled="actionInProgress" variant="outline"
                class="h-10 px-4 text-sm border-brand-navy text-brand-navy font-semibold">
                Resume Workflow
              </Button>
            </template>
            <template v-else-if="executionState?.allowed?.revise">
              <Button @click="$emit('executionAction', 'revise')" :disabled="actionInProgress"
                class="h-10 px-5 text-sm bg-brand-navy hover:bg-brand-dark text-white font-semibold shadow-sm">
                Resubmit for Approval
              </Button>
            </template>

            <span v-else-if="executionState?.awaiting_confirmation" role="status"
              class="rounded-full border border-amber-200 bg-amber-50 px-4 py-2 text-sm font-semibold text-amber-900">
              Awaiting Confirmation
            </span>

            <!-- Create Amendment Button -->
            <button
              type="button"
              :disabled="amendmentLocked"
              :title="amendmentLocked ? 'Amendments are locked because this contract is already signed' : 'Create an amendment request'"
              @click="!amendmentLocked && $emit('edit')"
              class="px-5 py-2 border rounded-lg text-sm font-semibold flex items-center gap-2 transition-colors shadow-sm"
              :class="amendmentLocked
                ? 'bg-slate-100 border-slate-200 text-slate-400 cursor-not-allowed opacity-75'
                : 'bg-white border-black/15 text-black/70 hover:text-black hover:bg-black/5'"
            >
              <Lock v-if="amendmentLocked" class="w-4 h-4 text-slate-400" />
              <FilePenLine v-else class="w-4 h-4 text-brand-blue" />
              Create Amendment
            </button>
          </template>
        </div>

        <!-- Secondary row: quieter timeline tools -->
        <div v-if="!showRejectInput" class="flex flex-wrap items-center justify-end gap-2">
          <!-- Version History Button -->
          <button @click="$emit('openHistory')"
            class="px-3.5 py-2 bg-white border border-black/10 text-black/55 hover:text-black hover:bg-black/5 rounded-lg text-[13px] font-medium flex items-center gap-1.5 transition-colors">
            <Clock class="w-3.5 h-3.5 text-brand-blue" />
            Version History
          </button>

          <!-- View Workflow Tracker Button -->
          <button @click="$emit('openWorkflowTracker')"
            class="px-3.5 py-2 bg-white border border-black/10 text-black/55 hover:text-black hover:bg-black/5 rounded-lg text-[13px] font-medium flex items-center gap-1.5 transition-colors">
            <Workflow class="w-3.5 h-3.5 text-brand-navy" />
            View Workflow Tracker
          </button>

          <!-- AI Risk Assessment Button -->
          <button v-if="!isSnapshot" @click="$emit('openRiskAssessment')"
            class="px-3.5 py-2 bg-white border border-black/10 text-black/55 hover:text-black hover:bg-black/5 rounded-lg text-[13px] font-medium flex items-center gap-1.5 transition-colors">
            <AlertTriangle class="w-3.5 h-3.5 text-brand-dark" />
            Risk Assessment
          </button>
        </div>
      </template>
    </div>

  </div>
</template>
