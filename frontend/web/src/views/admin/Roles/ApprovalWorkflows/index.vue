<script setup lang="ts">
import { computed, ref, onMounted, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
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
const validSubTabs: WorkflowSubTab[] = ['workflows', 'coverage', 'fallbacks']

const route = useRoute()
const router = useRouter()
const { success, error: toastError } = useToast()

const initialSubTab = validSubTabs.includes(route.query.subtab as WorkflowSubTab)
  ? (route.query.subtab as WorkflowSubTab)
  : 'workflows'
const activeSubTab = ref<WorkflowSubTab>(initialSubTab)

watch(activeSubTab, (val) => {
  const query = { ...route.query }
  if (val === 'workflows') {
    delete query.subtab
  } else {
    query.subtab = val
  }
  void router.replace({ query })
})

const {
  loading,
  error,
  contractTypes,
  fetchContractTypesWithWorkflows,
  saveWorkflow,
  deactivateWorkflow,
  reactivateContractType,
  deleteWorkflow,
  deleteContractType,
  getStoredEditAuthToken,
} = useWorkflowBuilder()

const drafts = computed(() => contractTypes.value.filter(type => type.is_active && type.draft_workflow))

function updateModalQuery(params: Record<string, string | undefined>) {
  const query: Record<string, any> = { ...route.query }
  for (const [k, v] of Object.entries(params)) {
    if (v === undefined) delete query[k]
    else query[k] = v
  }
  void router.replace({ query })
}

// ── Edit / Deactivate Warning & Password Gate ────────────────────────────
const showEditGate = ref(false)
const gateTarget = ref<{
  contractType: ContractTypeWithWorkflow
  workflowId?: number
  mode: 'edit' | 'deactivate'
  reason?: string
} | null>(null)

function openEditor(contractTypeId: number, workflowId?: number) {
  const ct = contractTypes.value.find(c => c.contract_type_id === contractTypeId)
  const hasExisting = (ct?.total_contracts_count ?? 0) > 0
  if (ct && hasExisting && !getStoredEditAuthToken(contractTypeId)) {
    gateTarget.value = { contractType: ct, workflowId, mode: 'edit' }
    showEditGate.value = true
    updateModalQuery({ modal: 'edit-gate', ct: String(contractTypeId), wf: workflowId ? String(workflowId) : undefined })
    return
  }
  router.push({ name: 'admin-workflow-editor', params: { contractTypeId, workflowId } })
}

function handleGateCancel() {
  gateTarget.value = null
  showEditGate.value = false
  updateModalQuery({ modal: undefined, ct: undefined, wf: undefined })
}

async function handleGateVerified(token: string) {
  const target = gateTarget.value
  gateTarget.value = null
  showEditGate.value = false
  updateModalQuery({ modal: undefined, ct: undefined, wf: undefined })
  if (!target) return

  if (target.mode === 'deactivate' && target.workflowId) {
    if (target.reason) {
      await runDeactivate(target.workflowId, target.reason, token)
    } else {
      deactivateTargetId.value = target.workflowId
      showDeactivateConfirm.value = true
      updateModalQuery({ modal: 'deactivate', wf: String(target.workflowId) })
    }
    return
  }

  await router.push({
    name: 'admin-workflow-editor',
    params: { contractTypeId: target.contractType.contract_type_id, workflowId: target.workflowId },
  })
}

function handleEditWorkflowByType(contractTypeId: number) {
  const ct = contractTypes.value.find(c => c.contract_type_id === contractTypeId)
  const targetWfId = ct?.draft_workflow?.id ?? ct?.active_workflow?.id
  openEditor(contractTypeId, targetWfId)
}

// ── Use as Template dialog state ─────────────────────────────────────────
const showTemplateDialog = ref(false)
const templateSource = ref<{ workflowId: number; name: string } | null>(null)

function openTemplate(workflowId: number, name: string) {
  templateSource.value = { workflowId, name }
  showTemplateDialog.value = true
}

async function handleTemplateCreated(payload: { contractTypeId: number; workflowId: number; contractTypeName: string }) {
  showTemplateDialog.value = false
  templateSource.value = null
  success('Draft created from template', `Opening draft workflow for "${payload.contractTypeName}".`)
  await refresh()
  await router.push({
    name: 'admin-workflow-editor',
    params: { contractTypeId: payload.contractTypeId, workflowId: payload.workflowId },
  })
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
    success('Draft deleted', 'The draft workflow has been removed.')
    showDeleteConfirm.value = false
    deleteTargetId.value = null
    await refresh()
  } catch (e: unknown) {
    toastError('Could not delete draft', e instanceof Error ? e.message : 'Something went wrong.')
  } finally {
    isDeleting.value = false
  }
}

// ── Archive & Deactivate Workflow ────────────────────────────────────────
const showDeactivateConfirm = ref(false)
const deactivateTargetId = ref<number | null>(null)
const isDeactivating = ref(false)

const deactivateTargetType = computed(() =>
  contractTypes.value.find(c => c.active_workflow?.id === deactivateTargetId.value) ?? null,
)

const deactivateImpactItems = computed(() => {
  const ct = deactivateTargetType.value
  const ongoing = ct?.in_progress_contracts_count ?? 0
  const total = ct?.total_contracts_count ?? 0
  return [
    `${total} total contract(s) linked · ${ongoing} currently ongoing.`,
    'This contract type will be deactivated, archived, and hidden from all Contract Type dropdowns.',
    'Existing ongoing contracts will fall back onto default Manager approval.',
  ]
})

function confirmDeactivate(workflowId: number) {
  deactivateTargetId.value = workflowId
  showDeactivateConfirm.value = true
  updateModalQuery({ modal: 'deactivate', wf: String(workflowId) })
}

function cancelDeactivate() {
  showDeactivateConfirm.value = false
  deactivateTargetId.value = null
  updateModalQuery({ modal: undefined, wf: undefined })
}

async function runDeactivate(workflowId: number, reason: string, editAuthToken?: string | null) {
  isDeactivating.value = true
  try {
    const res = await deactivateWorkflow(workflowId, reason, editAuthToken)
    const fallbackNote = res.fallbackContractsCount > 0
      ? ` ${res.fallbackContractsCount} ongoing contract(s) fell back to Manager approval.`
      : ''
    success('Workflow archived & deactivated', `Contract type hidden from dropdowns.${fallbackNote}`)
    showDeactivateConfirm.value = false
    deactivateTargetId.value = null
    updateModalQuery({ modal: undefined, ct: undefined, wf: undefined })
    await refresh()
  } catch (e: unknown) {
    const err = e as Error & { passwordRequired?: boolean }
    if (err?.passwordRequired) {
      showDeactivateConfirm.value = false
      const ct = contractTypes.value.find(c => c.active_workflow?.id === workflowId)
      if (ct) {
        gateTarget.value = { contractType: ct, workflowId, mode: 'deactivate', reason }
        showEditGate.value = true
        updateModalQuery({ modal: 'edit-gate', ct: String(ct.contract_type_id), wf: String(workflowId) })
      }
    } else {
      toastError('Could not deactivate workflow', err?.message ?? 'Something went wrong.')
    }
  } finally {
    isDeactivating.value = false
  }
}

async function executeDeactivate(reason: string) {
  if (!deactivateTargetId.value) return
  const ct = deactivateTargetType.value
  const token = ct ? getStoredEditAuthToken(ct.contract_type_id) : null
  await runDeactivate(deactivateTargetId.value, reason, token)
}

// ── Reactivate Contract Type ─────────────────────────────────────────────
async function handleReactivate(ct: ContractTypeWithWorkflow) {
  try {
    await reactivateContractType(ct.contract_type_id)
    success('Contract type reactivated', `"${ct.contract_type_name}" is available in dropdowns again.`)
    await refresh()
  } catch (e: unknown) {
    toastError('Could not reactivate', e instanceof Error ? e.message : 'Something went wrong.')
  }
}

// ── Delete Unused Contract Type ──────────────────────────────────────────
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

// ── Add Contract Type (auto-create draft & open editor) ──────────────────
const showAddContractTypeDialog = ref(false)

async function handleContractTypeCreated(created: ContractTypeWithWorkflow) {
  showAddContractTypeDialog.value = false
  try {
    const draft = await saveWorkflow({
      contract_type_id: created.contract_type_id,
      name: `${created.contract_type_name} Approval`,
      status: 'draft',
      resubmit_mode: 'restart',
      steps: [],
    })
    success('Contract type added', `Opening draft workflow for "${created.contract_type_name}".`)
    await refresh()
    await router.push({
      name: 'admin-workflow-editor',
      params: { contractTypeId: created.contract_type_id, workflowId: draft.id },
    })
  } catch {
    success('Contract type added', `"${created.contract_type_name}" is now available.`)
    await refresh()
    await router.push({
      name: 'admin-workflow-editor',
      params: { contractTypeId: created.contract_type_id },
    })
  }
}

function restoreModalFromQuery() {
  const modal = route.query.modal
  const wfId = route.query.wf ? Number(route.query.wf) : undefined
  const ctId = route.query.ct ? Number(route.query.ct) : undefined
  if (modal === 'deactivate' && wfId) {
    const match = contractTypes.value.find(c => c.active_workflow?.id === wfId)
    if (match) {
      deactivateTargetId.value = wfId
      showDeactivateConfirm.value = true
      return
    }
    updateModalQuery({ modal: undefined, ct: undefined, wf: undefined })
  } else if (modal === 'edit-gate' && ctId) {
    const match = contractTypes.value.find(c => c.contract_type_id === ctId)
    if (match && (match.total_contracts_count ?? 0) > 0) {
      gateTarget.value = { contractType: match, workflowId: wfId, mode: 'edit' }
      showEditGate.value = true
      return
    }
    updateModalQuery({ modal: undefined, ct: undefined, wf: undefined })
  }
}

const refresh = fetchContractTypesWithWorkflows
onMounted(async () => {
  await refresh()
  restoreModalFromQuery()
})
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
        <section aria-labelledby="workflows-by-type" class="rounded-xl border border-slate-200 bg-white overflow-hidden">
          <div class="border-b border-slate-200 p-4">
            <h3 id="workflows-by-type" class="font-semibold text-slate-900">Workflows by Contract Type</h3>
            <p class="font-montserrat text-xs text-slate-600">
              Each active type can have one active workflow. Deactivated types stay below and are hidden from dropdowns.
            </p>
          </div>
          <p v-if="!contractTypes.length" class="p-4 text-sm text-slate-600">No contract types are available.</p>
          <ul v-else class="divide-y divide-slate-200">
            <ContractTypeWorkflowRow
              v-for="ct in contractTypes"
              :key="ct.contract_type_id"
              :contract-type="ct"
              @create="openEditor(ct.contract_type_id)"
              @edit="(workflowId: number) => openEditor(ct.contract_type_id, workflowId)"
              @duplicate="openTemplate"
              @deactivate="confirmDeactivate"
              @reactivate="handleReactivate(ct)"
              @delete-type="confirmDeleteContractType(ct)"
            />
          </ul>
        </section>
      </template>

      <DuplicateWorkflowDialog
        v-if="showTemplateDialog && templateSource"
        :open="showTemplateDialog"
        :source-workflow-id="templateSource.workflowId"
        :source-name="templateSource.name"
        @close="showTemplateDialog = false"
        @duplicated="handleTemplateCreated"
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
      :mode="gateTarget?.mode ?? 'edit'"
      @verified="handleGateVerified"
      @cancel="handleGateCancel"
    />

    <WorkflowRemarkDialog
      v-model:open="showDeleteConfirm"
      title="Delete Draft Workflow"
      description="Removes this draft workflow from the list. Historical runs, if any, remain archived safely."
      confirm-label="Yes, Delete Draft"
      variant="destructive"
      icon="trash"
      :loading="isDeleting"
      @confirm="executeDelete"
    />

    <WorkflowRemarkDialog
      v-model:open="showDeactivateConfirm"
      :title="`Archive & Deactivate · ${deactivateTargetType?.contract_type_name ?? ''}`"
      description="Please review the impact before disabling this contract type's approval workflow."
      :impact-items="deactivateImpactItems"
      confirm-label="Yes, Archive & Deactivate"
      variant="destructive"
      icon="power"
      :loading="isDeactivating"
      @confirm="executeDeactivate"
      @cancel="cancelDeactivate"
    />

    <WorkflowRemarkDialog
      v-model:open="showDeleteTypeConfirm"
      :title="`Delete Contract Type · ${deleteTypeTarget?.contract_type_name ?? ''}`"
      description="Unused contract types are permanently deleted from the system."
      confirm-label="Yes, Delete Type"
      variant="destructive"
      icon="trash"
      :loading="isDeletingType"
      @confirm="executeDeleteContractType"
    />
  </div>
</template>
