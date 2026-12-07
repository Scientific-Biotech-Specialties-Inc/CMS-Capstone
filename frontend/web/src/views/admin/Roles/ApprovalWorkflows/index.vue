<script setup lang="ts">
import { computed, ref, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { AlertCircle, Plus } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { useToast } from '@/composables/useToast'
import { useWorkflowBuilder } from '@/composables/useWorkflowBuilder'
import { onDomainSync } from '@/composables/useRealtimeSync'
import type { ContractTypeWithWorkflow } from '@/types/workflow'
import ContractTypeWorkflowRow from './ContractTypeWorkflowRow.vue'
import WorkflowDraftList from './WorkflowDraftList.vue'
import DuplicateWorkflowDialog from './DuplicateWorkflowDialog.vue'
import AddContractTypeDialog from './AddContractTypeDialog.vue'
import RoleFallbacksPanel from './RoleFallbacksPanel.vue'
import StuckApprovalsPanel from './StuckApprovalsPanel.vue'
import WorkflowEditWarningDialog from './WorkflowEditWarningDialog.vue'
import WorkflowRemarkDialog from './WorkflowRemarkDialog.vue'

type WorkflowSubTab = 'workflows' | 'fallbacks' | 'coverage'
const activeSubTab = ref<WorkflowSubTab>('workflows')

const { success, error: toastError } = useToast()
const router = useRouter()

const {
  loading,
  error,
  contractTypes,
  fetchContractTypesWithWorkflows,
  fetchWorkflow,
  deleteWorkflow,
  deleteContractType,
  saveWorkflow,
  getStoredEditAuthToken,
} = useWorkflowBuilder()

const drafts = computed(() => contractTypes.value.filter(type => type.draft_workflow))

// ── Edit Warning & Password Gate ─────────────────────────────────────────
const showEditGate = ref(false)
const gateTarget = ref<{ contractType: ContractTypeWithWorkflow; workflowId?: number } | null>(null)

function openEditor(contractTypeId: number, workflowId?: number) {
  const ct = contractTypes.value.find(c => c.contract_type_id === contractTypeId)
  const hasExisting = (ct?.total_contracts_count ?? 0) > 0
  if (ct && hasExisting && !getStoredEditAuthToken(contractTypeId)) {
    gateTarget.value = { contractType: ct, workflowId }
    showEditGate.value = true
    return
  }
  router.push({ name: 'admin-workflow-editor', params: { contractTypeId, workflowId } })
}

function handleGateVerified() {
  const target = gateTarget.value
  gateTarget.value = null
  showEditGate.value = false
  if (target) {
    router.push({
      name: 'admin-workflow-editor',
      params: { contractTypeId: target.contractType.contract_type_id, workflowId: target.workflowId },
    })
  }
}

function handleEditWorkflowByType(contractTypeId: number) {
  const ct = contractTypes.value.find(c => c.contract_type_id === contractTypeId)
  const targetWfId = ct?.draft_workflow?.id ?? ct?.active_workflow?.id
  openEditor(contractTypeId, targetWfId)
}

// ── Duplicate dialog state ───────────────────────────────────────────────
const showDuplicateDialog = ref(false)
const duplicateSource = ref<{ workflowId: number; name: string } | null>(null)

function openDuplicate(workflowId: number, name: string) {
  duplicateSource.value = { workflowId, name }
  showDuplicateDialog.value = true
}

async function handleDuplicated() {
  showDuplicateDialog.value = false
  duplicateSource.value = null
  success('Workflow duplicated', 'A new draft has been created from the copy.')
  await refresh()
}

// ── Delete Draft Workflow ────────────────────────────────────────────────
const showDeleteConfirm = ref(false)
const deleteTargetId = ref<number | null>(null)
const isDeleting = ref(false)

function confirmDelete(workflowId: number) {
  deleteTargetId.value = workflowId
  showDeleteConfirm.value = true
}

async function executeDelete(reason: string) {
  if (!deleteTargetId.value) return
  isDeleting.value = true
  try {
    await deleteWorkflow(deleteTargetId.value, reason)
    success('Workflow deleted', 'The workflow has been removed.')
    showDeleteConfirm.value = false
    await refresh()
  } catch (e: unknown) {
    toastError('Could not delete workflow', e instanceof Error ? e.message : 'Something went wrong.')
  } finally {
    isDeleting.value = false
  }
}

// ── Deactivate Workflow ──────────────────────────────────────────────────
const showDeactivateConfirm = ref(false)
const deactivateTargetId = ref<number | null>(null)
const isDeactivating = ref(false)

function confirmDeactivate(workflowId: number) {
  deactivateTargetId.value = workflowId
  showDeactivateConfirm.value = true
}

async function executeDeactivate(reason: string) {
  if (!deactivateTargetId.value) return
  isDeactivating.value = true
  try {
    const existing = await fetchWorkflow(deactivateTargetId.value)
    if (!existing) throw new Error('Workflow not found.')
    await saveWorkflow(
      {
        contract_type_id: existing.contract_type_id,
        name: existing.name,
        status: 'draft',
        resubmit_mode: existing.resubmit_mode,
        edit_remark: reason,
        edit_auth_token: getStoredEditAuthToken(existing.contract_type_id) ?? undefined,
        execution_reviewers: existing.execution_reviewers ?? undefined,
        steps: existing.steps,
      },
      deactivateTargetId.value,
    )
    success('Workflow deactivated', 'The workflow has been set back to draft.')
    showDeactivateConfirm.value = false
    await refresh()
  } catch (e: unknown) {
    const err = e as Error & { passwordRequired?: boolean }
    if (err?.passwordRequired) {
      showDeactivateConfirm.value = false
      const existing = await fetchWorkflow(deactivateTargetId.value)
      const ct = contractTypes.value.find(c => c.contract_type_id === existing?.contract_type_id)
      if (ct) {
        gateTarget.value = { contractType: ct, workflowId: deactivateTargetId.value }
        showEditGate.value = true
      }
    } else {
      toastError('Could not deactivate workflow', err?.message ?? 'Something went wrong.')
    }
  } finally {
    isDeactivating.value = false
  }
}

// ── Delete Contract Type ─────────────────────────────────────────────────
const showDeleteTypeConfirm = ref(false)
const deleteTypeTarget = ref<ContractTypeWithWorkflow | null>(null)
const isDeletingType = ref(false)

function confirmDeleteContractType(ct: ContractTypeWithWorkflow) {
  deleteTypeTarget.value = ct
  showDeleteTypeConfirm.value = true
}

async function executeDeleteContractType(reason: string) {
  if (!deleteTypeTarget.value) return
  isDeletingType.value = true
  try {
    const res = await deleteContractType(deleteTypeTarget.value.contract_type_id, reason)
    success(
      res.mode === 'archived' ? 'Contract type archived' : 'Contract type deleted',
      res.message,
    )
    showDeleteTypeConfirm.value = false
    deleteTypeTarget.value = null
    await refresh()
  } catch (e: unknown) {
    toastError('Could not delete contract type', e instanceof Error ? e.message : 'Something went wrong.')
  } finally {
    isDeletingType.value = false
  }
}

// ── Add Contract Type & Load ─────────────────────────────────────────────
const showAddContractTypeDialog = ref(false)

async function handleContractTypeCreated(created: ContractTypeWithWorkflow) {
  showAddContractTypeDialog.value = false
  success('Contract type added', `"${created.contract_type_name}" is now available.`)
  await refresh()
}

const refresh = fetchContractTypesWithWorkflows
onMounted(refresh)
onDomainSync(['workflows', 'approvals'], () => {
  void refresh()
})
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h2 class="text-sm font-semibold text-black">Approval Workflows</h2>
        <p class="mt-1 font-montserrat text-xs text-slate-600">
          Manage internal approval and execution reviewers for each contract type.
        </p>
      </div>
      <Button v-if="activeSubTab === 'workflows'" @click="showAddContractTypeDialog = true"
        class="h-9 px-3.5 text-sm bg-brand-navy hover:bg-brand-dark text-white shadow-sm shrink-0">
        <Plus class="w-4 h-4" /> Add Contract Type
      </Button>
    </div>

    <div class="flex items-center gap-1 bg-slate-100 rounded-xl p-1 max-w-full overflow-x-auto w-fit border border-slate-200">
      <button
        type="button"
        class="px-3.5 py-1.5 text-xs font-semibold rounded-lg transition-all whitespace-nowrap shrink-0"
        :class="activeSubTab === 'workflows' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-500 hover:text-slate-800'"
        @click="activeSubTab = 'workflows'"
      >
        Contract Workflows
      </button>
      <button
        type="button"
        class="px-3.5 py-1.5 text-xs font-semibold rounded-lg transition-all whitespace-nowrap shrink-0"
        :class="activeSubTab === 'coverage' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-500 hover:text-slate-800'"
        @click="activeSubTab = 'coverage'"
      >
        Stuck Approvals &amp; Coverage
      </button>
      <button
        type="button"
        class="px-3.5 py-1.5 text-xs font-semibold rounded-lg transition-all whitespace-nowrap shrink-0"
        :class="activeSubTab === 'fallbacks' ? 'bg-white text-slate-900 shadow-xs' : 'text-slate-500 hover:text-slate-800'"
        @click="activeSubTab = 'fallbacks'"
      >
        Role Fallbacks
      </button>
    </div>

    <StuckApprovalsPanel v-if="activeSubTab === 'coverage'" @edit-workflow="handleEditWorkflowByType" />
    <RoleFallbacksPanel v-else-if="activeSubTab === 'fallbacks'" />
    <template v-else>
      <ul v-if="loading && !contractTypes.length" aria-busy="true" aria-label="Loading approval workflows" class="divide-y divide-slate-200 rounded-xl border border-slate-200 bg-white">
        <li v-for="i in 4" :key="i" class="flex gap-4 p-4">
          <span class="h-8 flex-1 animate-pulse rounded-md bg-slate-100" />
          <span class="h-8 flex-1 animate-pulse rounded-md bg-slate-100" />
        </li>
      </ul>

      <div v-else-if="error"
        class="flex items-center gap-3 p-4 rounded-xl border border-red-200 bg-red-50 text-red-700 text-sm">
        <AlertCircle class="w-4 h-4 shrink-0" />
        <span>{{ error }}</span>
        <Button variant="outline" size="sm" class="ml-auto" @click="refresh">Retry</Button>
      </div>

      <template v-else>
        <WorkflowDraftList :contract-types="drafts" @edit="openEditor" @delete="confirmDelete" />
        <section aria-labelledby="workflows-by-type" class="rounded-xl border border-slate-200 bg-white">
          <div class="border-b border-slate-200 p-4">
            <h3 id="workflows-by-type" class="font-semibold text-slate-900">Workflows by Contract Type</h3>
            <p class="font-montserrat text-xs text-slate-600">Each type can have one active workflow. Otherwise, new contracts use manager approval.</p>
          </div>
          <p v-if="!contractTypes.length" class="p-4 text-sm text-slate-600">No contract types are available.</p>
          <ul v-else class="divide-y divide-slate-200">
            <ContractTypeWorkflowRow
              v-for="ct in contractTypes"
              :key="ct.contract_type_id"
              :contract-type="ct"
              @create="openEditor(ct.contract_type_id)"
              @edit="(workflowId: number) => openEditor(ct.contract_type_id, workflowId)"
              @duplicate="openDuplicate"
              @deactivate="confirmDeactivate"
              @delete-type="confirmDeleteContractType(ct)"
            />
          </ul>
        </section>
      </template>

      <DuplicateWorkflowDialog
        v-if="showDuplicateDialog && duplicateSource"
        :open="showDuplicateDialog"
        :source-workflow-id="duplicateSource.workflowId"
        :source-name="duplicateSource.name"
        :contract-types="contractTypes"
        @close="showDuplicateDialog = false"
        @duplicated="handleDuplicated"
      />

      <AddContractTypeDialog
        :open="showAddContractTypeDialog"
        @close="showAddContractTypeDialog = false"
        @created="handleContractTypeCreated"
      />
    </template>

    <WorkflowEditWarningDialog
      v-model:open="showEditGate"
      :contract-type="gateTarget?.contractType ?? null"
      @verified="handleGateVerified"
    />

    <WorkflowRemarkDialog
      v-model:open="showDeleteConfirm"
      title="Delete Draft Workflow"
      description="Workflows that have already been used by a contract cannot be deleted."
      confirm-label="Yes, Delete"
      variant="destructive"
      :loading="isDeleting"
      @confirm="executeDelete"
    />

    <WorkflowRemarkDialog
      v-model:open="showDeactivateConfirm"
      title="Deactivate Workflow"
      description="New contracts of this type will use manager approval. Existing contracts keep their assigned workflow."
      confirm-label="Yes, Deactivate"
      variant="destructive"
      :loading="isDeactivating"
      @confirm="executeDeactivate"
    />

    <WorkflowRemarkDialog
      v-model:open="showDeleteTypeConfirm"
      :title="`Delete Contract Type · ${deleteTypeTarget?.contract_type_name ?? ''}`"
      description="Unused contract types are permanently deleted. Historical types with completed contracts are archived cleanly."
      :warning-text="(deleteTypeTarget?.total_contracts_count ?? 0) > 0 ? `This category currently has ${deleteTypeTarget?.total_contracts_count} historical or active contract(s).` : undefined"
      confirm-label="Yes, Delete Type"
      variant="destructive"
      :loading="isDeletingType"
      @confirm="executeDeleteContractType"
    />
  </div>
</template>
