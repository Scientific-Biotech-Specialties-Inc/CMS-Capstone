<script setup lang="ts">
import { ref, reactive, computed, onMounted, watch, watchEffect } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { FileX, Clock } from 'lucide-vue-next'
import { useAmendmentStore } from '@/composables/useAmendmentStore'
import { setBreadcrumbTitle } from '@/composables/useBreadcrumbs'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/composables/useAuth'
import { useToast } from '@/composables/useToast'
import { useApiCache, resolveCreatorName } from '@/composables/useApiCache'
import { onDomainSync } from '@/composables/useRealtimeSync'
import { useHighRiskApproval } from '@/composables/useHighRiskApproval'
import { useEmailPreferences } from '@/composables/useEmailPreferences'
import { useCreateContractDraft } from '@/composables/useCreateContractDraft'
import { useNotifications } from '@/composables/useNotifications'
import { isContractSignedLocked, remainingDays } from '@/types/contract'
import type { ContractApprovalStatus, ContractWorkflowStatus, ContractRegion, EquipmentItem, UploadedDoc, SupportingExpenseSummary } from '@/types/contract'
import { createEmptyEquipmentRow, mapApiEquipmentItems, serializeEquipmentItemsForApi } from '@/composables/usePrsContractHandoff'
import type { StoredContract } from '@/composables/useContractStore'
import ContractDetailHeader       from './ContractDetailHeader.vue'
import ContractInfoSection        from './ContractInfoSection.vue'
import ContractDocumentsSection   from './ContractDocumentsSection.vue'
import ContractExecutionSection   from './ContractExecutionSection.vue'
import InternalApprovalActions    from './InternalApprovalActions.vue'
import ApprovalEscalationBar      from './ApprovalEscalationBar.vue'
import NudgeApproverDialog        from './NudgeApproverDialog.vue'
import SermsExpenseSummarySection from '@/components/shared/SermsExpenseSummarySection.vue'
import VersionHistoryDrawer     from './VersionHistoryDrawer.vue'
import ConfirmationDialog       from '@/components/shared/ConfirmationDialog.vue'
import RejectionReasonModal     from './RejectionReasonModal.vue'
import HighRiskApprovalModal    from '@/components/shared/HighRiskApprovalModal.vue'
import DocumentIntegrityBadge   from '@/components/shared/DocumentIntegrityBadge.vue'
import WorkflowTrackerModal     from '@/components/shared/ContractWorkflowTracker/WorkflowTrackerModal.vue'
import ExecutionActionDialog    from './ExecutionActionDialog.vue'
import type { WorkflowGroup, WorkflowProgress } from '@/types/contractWorkflow'
import { nudgeLabelFor } from '@/types/contractWorkflow'
import { compareSnapshotToCurrent, computeVersionDiff } from '@/utils/versionHistoryDiff'
import { useApprovalProgress } from '@/composables/useApprovalProgress'
import { stageRequiresDocument, useContractExecution, type ExecutionAction } from '@/composables/useContractExecution'
import { AlertCircle, Lock } from 'lucide-vue-next'

const route  = useRoute()
const router = useRouter()
const { state: authState, role, navGroup, hasPermission } = useAuth()
const isManager = computed(() => role.value === 'Manager' || role.value === 'Admin')
const isOwner   = computed(() => !!contract.value && (contract.value.approvalStatus === 'Draft' || !contract.value.createdBy.startsWith('User #')))
const isExpiredLocked = computed(() => {
  if (!contract.value || contract.value.approvalStatus === 'Draft') return false
  if (contract.value.isExpiredReadOnly) return true
  if (!contract.value.endDate) return false
  return remainingDays(contract.value.endDate) < 0
})
const canRenewDraft = computed(() =>
  hasPermission('cms.contracts.create')
  || ['Admin', 'Super Admin', 'Employee', 'Sales', 'Manager'].includes(role.value ?? '')
)
const canEscalateApproval = computed(() => {
  if (!contract.value || isExpiredLocked.value) return false
  if (['Approved', 'Rejected', 'Draft'].includes(contract.value.approvalStatus)) return false
  if (['Admin', 'Super Admin'].includes(role.value ?? '')) return false
  const myId = authState.user?.id ?? null
  return myId !== null && contract.value.createdById !== null && contract.value.createdById === myId
})
const canUseContractGenerator = computed(() => hasPermission('cms.ai.contract_generator'))
const canManageDraft = computed(() => {
  if (!contract.value) return false
  if (contract.value.approvalStatus !== 'Draft') return true
  const source = contract.value.sourceSystem
  if (source === 'PRS' || source === 'SERMS') {
    if (route.path.startsWith('/admin') || route.path.startsWith('/manager')) return false
    if (navGroup.value) return navGroup.value === 'staff'
    return !['Manager', 'Admin', 'Super Admin', 'CEO', 'Finance Manager', 'Supervisor', 'IT Admin'].includes(role.value ?? '')
  }
  return true
})
const { success, error } = useToast()
const { state: cacheState, fetchContracts, updateContractInCache, invalidateContracts, invalidateRequests } = useApiCache()
const { draft, saveDraft, setGeneratedDoc, clearDraft } = useCreateContractDraft()
const { notifications } = useNotifications()

const id = route.params.id as string

const contract        = ref<StoredContract | null>(null)
const loadingContract = ref(true)
const savingEdit      = ref(false)

// ── Visual Contract Workflow Tracker — live data (Phase 6) ────────────────
// Primary source is GET /contracts/{id}/approval-progress via
// useApprovalProgress (engine:false → empty status, decision #9). The
// `?workflowMock=A..E` scenarios below are a dev-only override for
// exercising every visual state without seeded engine data — they apply
// only when the query param is explicitly present.
const { workflow: liveWorkflow, status: liveTrackerStatus, isEngine, currentStepRoles, myTasks, escalatableTasks, decide, fetchProgress: fetchWorkflowProgress, retry: retryWorkflow } = useApprovalProgress()
const mockExecutionGroups: WorkflowGroup[] = [
  { id: 'eg1', mode: 'sequential', nodes: [{ id: 'en1', title: 'SBSI Review', status: 'completed', actedAt: '2026-09-26T09:00:00Z', subText: 'Confirmed · Reviewers: Manager', delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
  { id: 'eg2', mode: 'sequential', nodes: [{ id: 'en2', title: 'Client Review', status: 'active', actedAt: null, subText: 'In progress · Reviewers: Manager', delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
  { id: 'eg3', mode: 'sequential', nodes: [{ id: 'en3', title: 'For Signing', status: 'pending', actedAt: null, subText: 'Awaiting signed document · Reviewers: Manager, CEO', delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
  { id: 'eg4', mode: 'sequential', nodes: [{ id: 'en4', title: 'Signed', status: 'pending', actedAt: null, subText: 'Pending · Reviewers: Manager', delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
  { id: 'eg5', mode: 'sequential', nodes: [{ id: 'en5', title: 'Notarized PDF', status: 'pending', actedAt: null, subText: 'Optional post-signing step · Reviewers: Manager', delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
]
const workflowMockScenarios: Record<string, WorkflowProgress> = {
  // Scenario A: normal progress — some completed, one active, rest pending.
  A: {
    contractId: 'CTR-1001', currentRun: 1,
    executionGroups: mockExecutionGroups,
    runs: [{ runNumber: 1, groups: [
      { id: 'g1', mode: 'sequential', nodes: [{ id: 'n1', title: 'Contract created', status: 'completed', actedAt: '2026-09-26T09:00:00Z', subText: 'Submitted by Procurement', delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
      { id: 'g2', mode: 'sequential', nodes: [{ id: 'n2', title: 'Regulatory', status: 'completed', actedAt: '2026-09-28T14:30:00Z', subText: 'Compliant with regional rules', delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
      { id: 'g3', mode: 'sequential', nodes: [{ id: 'n3', title: 'Sales', status: 'active', actedAt: null, subText: null, delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
      { id: 'g4', mode: 'sequential', nodes: [{ id: 'n4', title: 'Accounting', status: 'pending', actedAt: null, subText: null, delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
      { id: 'g5', mode: 'sequential', nodes: [{ id: 'n5', title: 'CEO (for review)', status: 'pending', actedAt: null, subText: null, delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
    ] }],
  },
  // Scenario B: rejection — Sales rejects, downstream steps stay pending.
  B: {
    contractId: 'CTR-1002', currentRun: 1,
    executionGroups: mockExecutionGroups,
    runs: [{ runNumber: 1, groups: [
      { id: 'g1', mode: 'sequential', nodes: [{ id: 'n1', title: 'Contract created', status: 'completed', actedAt: '2026-09-26T09:00:00Z', subText: 'Submitted by Procurement', delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
      { id: 'g2', mode: 'sequential', nodes: [{ id: 'n2', title: 'Regulatory', status: 'completed', actedAt: '2026-09-28T14:30:00Z', subText: 'Compliant with regional rules', delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
      { id: 'g3', mode: 'sequential', nodes: [{ id: 'n3', title: 'Sales', status: 'rejected', actedAt: '2026-09-30T10:15:00Z', subText: 'Pricing terms need revision', delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
      { id: 'g4', mode: 'sequential', nodes: [{ id: 'n4', title: 'Accounting', status: 'pending', actedAt: null, subText: null, delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
      { id: 'g5', mode: 'sequential', nodes: [{ id: 'n5', title: 'CEO (for review)', status: 'pending', actedAt: null, subText: null, delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
    ] }],
  },
  // Scenario C: parallel group + delegation on the final step, plus a
  // renamed-role indicator on Regulatory to exercise decision #14.
  C: {
    contractId: 'CTR-1003', currentRun: 1,
    executionGroups: mockExecutionGroups,
    runs: [{ runNumber: 1, groups: [
      { id: 'g1', mode: 'sequential', nodes: [{ id: 'n1', title: 'Contract created', status: 'completed', actedAt: '2026-09-26T09:00:00Z', subText: 'Submitted by Procurement', delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
      { id: 'g2', mode: 'sequential', nodes: [{ id: 'n2', title: 'Regulatory Officer', status: 'completed', actedAt: '2026-09-28T14:30:00Z', subText: 'Compliant with regional rules', delegation: null, roleDeleted: false, roleRenamedFrom: 'Regulatory' }] },
      { id: 'g3', mode: 'parallel', nodes: [
        { id: 'n3a', title: 'Sales', status: 'completed', actedAt: '2026-09-29T11:00:00Z', subText: null, delegation: null, roleDeleted: false, roleRenamedFrom: null },
        { id: 'n3b', title: 'Accounting', status: 'active', actedAt: null, subText: null, delegation: null, roleDeleted: false, roleRenamedFrom: null },
      ] },
      { id: 'g4', mode: 'sequential', nodes: [{ id: 'n4', title: 'CEO (for review)', status: 'completed', actedAt: '2026-10-01T08:00:00Z', subText: null, delegation: { delegateName: 'Alex Reyes', onBehalfOfRole: 'CEO' }, roleDeleted: false, roleRenamedFrom: null }] },
    ] }],
  },
  // Scenario D: parallel rejection — Sales rejects, Accounting's sibling
  // task is canceled (not rejected), per spec 5.4.
  D: {
    contractId: 'CTR-1004', currentRun: 1,
    executionGroups: mockExecutionGroups,
    runs: [{ runNumber: 1, groups: [
      { id: 'g1', mode: 'sequential', nodes: [{ id: 'n1', title: 'Contract created', status: 'completed', actedAt: '2026-09-26T09:00:00Z', subText: null, delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
      { id: 'g2', mode: 'sequential', nodes: [{ id: 'n2', title: 'Regulatory', status: 'completed', actedAt: '2026-09-28T14:30:00Z', subText: null, delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
      { id: 'g3', mode: 'parallel', nodes: [
        { id: 'n3a', title: 'Sales', status: 'rejected', actedAt: '2026-09-30T10:15:00Z', subText: 'Pricing terms need revision', delegation: null, roleDeleted: false, roleRenamedFrom: null },
        { id: 'n3b', title: 'Accounting', status: 'canceled', actedAt: null, subText: null, delegation: null, roleDeleted: false, roleRenamedFrom: null },
      ] },
      { id: 'g4', mode: 'sequential', nodes: [{ id: 'n4', title: 'CEO (for review)', status: 'pending', actedAt: null, subText: null, delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
    ] }],
  },
  // Scenario E: restart — run 1 ended rejected (collapsed history), run 2
  // in progress. Also exercises the deleted-role warning icon.
  E: {
    contractId: 'CTR-1005', currentRun: 2,
    executionGroups: mockExecutionGroups,
    runs: [
      { runNumber: 1, groups: [
        { id: 'g1-r1', mode: 'sequential', nodes: [{ id: 'n1-r1', title: 'Contract created', status: 'completed', actedAt: '2026-08-01T09:00:00Z', subText: null, delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
        { id: 'g2-r1', mode: 'sequential', nodes: [{ id: 'n2-r1', title: 'Regulatory', status: 'rejected', actedAt: '2026-08-05T10:00:00Z', subText: 'Missing permit documentation', delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
      ] },
      { runNumber: 2, groups: [
        { id: 'g1-r2', mode: 'sequential', nodes: [{ id: 'n1-r2', title: 'Contract created', status: 'completed', actedAt: '2026-09-26T09:00:00Z', subText: null, delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
        { id: 'g2-r2', mode: 'sequential', nodes: [{ id: 'n2-r2', title: 'Compliance Reviewer', status: 'active', actedAt: null, subText: null, delegation: null, roleDeleted: true, roleRenamedFrom: null }] },
      ] },
    ],
  },
  // Scenario F: on-hold step — the Accounting role currently has no
  // active holders (decision #12): amber badge, current-step emphasis.
  F: {
    contractId: 'CTR-1006', currentRun: 1,
    executionGroups: mockExecutionGroups,
    runs: [{ runNumber: 1, groups: [
      { id: 'g1', mode: 'sequential', nodes: [{ id: 'n1', title: 'Contract created', status: 'completed', actedAt: '2026-09-26T09:00:00Z', subText: 'Submitted by Procurement', delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
      { id: 'g2', mode: 'sequential', nodes: [{ id: 'n2', title: 'Regulatory', status: 'completed', actedAt: '2026-09-28T14:30:00Z', subText: null, delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
      { id: 'g3', mode: 'sequential', nodes: [{ id: 'n3', title: 'Accounting', status: 'on_hold', actedAt: null, subText: null, delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
      { id: 'g4', mode: 'sequential', nodes: [{ id: 'n4', title: 'CEO (for review)', status: 'pending', actedAt: null, subText: null, delegation: null, roleDeleted: false, roleRenamedFrom: null }] },
    ] }],
  },
}

const workflowTracker = computed<WorkflowProgress | null>(() => {
  const scenario = route.query.workflowMock as string | undefined
  if (scenario) return workflowMockScenarios[scenario] ?? workflowMockScenarios.A
  return liveWorkflow.value
})
const workflowTrackerStatus = computed(() => {
  if (route.query.workflowMock) return (workflowTracker.value ? 'ready' as const : 'empty' as const)
  return liveTrackerStatus.value
})
function handleWorkflowRetry() {
  retryWorkflow(id)
}

// ── Phase 7: generalized nudge (decision #13) ────────────────────────────
// Engine-routed contracts nudge the current step's role(s) via
// POST /notify-step; legacy contracts (empty currentStepRoles) fall back
// to the historic manager-targeted endpoint. The button label derives
// from the progress response, not the tracker nodes.
const nudgeLabel = computed(() => nudgeLabelFor(currentStepRoles.value))
const isEngineRouted = computed(() => contract.value?.hasPendingApprovalWorkflow === true || isEngine.value)
const showWorkflowTracker = ref(false)
watch(() => route.query.execution, value => {
  if (value === '1') showWorkflowTracker.value = true
})

const amendmentStore = useAmendmentStore()
const viewingSnapshotVersion = ref<number | null>(null)
const viewingSnapshotDate    = ref<string>('')

const displayedContract = computed<StoredContract | null>(() => {
  if (!contract.value) return null
  if (viewingSnapshotVersion.value === null) return contract.value

  const snaps = amendmentStore.versionHistory.value[contract.value.id] || []
  const found = snaps.find(s => s.version === viewingSnapshotVersion.value)
  if (!found) return contract.value

  return {
    ...contract.value,
    businessPartner: found.businessPartner,
    category:        found.category,
    itemCode:        found.itemCode,
    description:     found.description,
    serialNo:        found.serialNo,
    sbuNumber:       found.sbuNumber,
    region:          found.region,
    startDate:       found.startDate,
    endDate:         found.endDate,
    docs:            found.docs,
  }
})

watchEffect(() => {
  if (displayedContract.value?.businessPartner) {
    setBreadcrumbTitle(displayedContract.value.businessPartner)
  }
})

const days = computed(() => displayedContract.value ? remainingDays(displayedContract.value.endDate) : 0)

const backPath = computed(() => {
  if (route.path.startsWith('/admin')) return '/admin/contracts'
  if (route.path.startsWith('/manager')) return '/manager/contracts'
  return '/sales/contracts'
})

const riskAssessmentPath = computed(() => `${backPath.value}/${id}/risk-assessment`)

const apiBase = import.meta.env.VITE_CONTRACT_API_URL as string

function normalizeDocumentUrl(url?: string): string {
  if (!url) return ''
  if (url.startsWith('blob:')) return url
  const baseDomain = apiBase.replace(/\/api$/, '')
  if (url.startsWith('/storage')) {
    return `${baseDomain}${url}`
  }
  if (url.startsWith('http://localhost/storage')) {
    return url.replace('http://localhost', baseDomain)
  }
  return url
}

function mapApiToContract(data: any): StoredContract {
  const user = authState.user
  const firstName = (user as any)?.profile?.first_name || user?.first_name
  const lastName = (user as any)?.profile?.last_name || user?.last_name
  const createdBy = resolveCreatorName(data, user?.id ?? null, firstName, lastName)

  return {
    id:              String(data.contract_code || data.contract_id),
    contractCode:    data.contract_code,
    contractDbId:    data.contract_db_id || (typeof data.contract_id === 'number' ? data.contract_id : undefined),
    businessPartner: data.bp_name ?? '',
    category:        data.category ?? '',
    itemCode:        data.item_code ?? '',
    description:     data.description ?? '',
    productSnapshot: data.product_snapshot,
    prsClosingOutcome: data.prs_closing_outcome,
    serialNo:        data.serial_number ?? '',
    sbuNumber:       data.sbu_number ?? '',
    sbsiBranch:      data.sbsi_branch ?? '',
    equipmentName:   data.equipment_name ?? '',
    brand:           data.brand ?? '',
    model:           data.model ?? '',
    equipmentItems:  mapApiEquipmentItems(data),
    region:          (data.region ?? '') as ContractRegion,
    startDate:       data.start_date ?? '',
    endDate:         data.end_date ?? '',
    approvalStatus:  (data.approval_status ?? 'Pending') as ContractApprovalStatus,
    workflowStatus:  (data.workflow_status ?? null) as ContractWorkflowStatus | null,
    lifecycleStatus: data.lifecycle_status,
    isExpiredReadOnly: Boolean(data.is_expired_readonly),
    executionRequired: data.execution_required,
    hasPendingApprovalWorkflow: data.has_pending_approval_workflow,
    rejectionReason: data.rejection_reason ?? undefined,
    contractLink:    '',
    createdBy,
    createdById: data.created_by !== null && data.created_by !== undefined ? Number(data.created_by) : null,
    docs: (data.documents ?? []).map((d: any): UploadedDoc => ({
      id: d.document_id || d._id,
      name: d.file_name,
      type: d.file_type as 'pdf' | 'docx',
      size: d.file_size ?? 0,
      previewUrl: normalizeDocumentUrl(d.document_url),
      uploadStatus: 'success',
      category: d.doc_category,
      isCurrentDraft: d.is_current_draft,
      isPrimary: d.is_primary,
      signerName: d.signer_name,
      fileAvailable: d.file_available,
      fileStatus: d.file_status,
    })),
    sourceSystem: data.source_system ?? null,
    sourceReferenceId: data.source_reference_id ?? null,
    supportingExpenseSummary: mapExpenseSummary(data.supporting_expense_summary),
  }
}

function mapExpenseSummary(raw: any): SupportingExpenseSummary | null {
  if (!raw || typeof raw !== 'object') return null
  return {
    vendorName: String(raw.vendor_name ?? ''),
    tinNumber: raw.tin_number ? String(raw.tin_number) : null,
    occurrenceCount: Number(raw.occurrence_count ?? 0),
    totalSpend: Number(raw.total_spend ?? 0),
    periodStart: String(raw.period_start ?? ''),
    periodEnd: String(raw.period_end ?? ''),
    expenseItems: Array.isArray(raw.expense_items)
      ? raw.expense_items.map((item: any) => ({
          date: String(item.date ?? ''),
          amount: Number(item.amount ?? 0),
          reference: String(item.reference ?? ''),
        }))
      : [],
  }
}

function loadLocalContract() {
  const c = (cacheState.contracts || []).find(item => 
    item.id === id || 
    item.contractCode === id || 
    (item.contractDbId !== undefined && String(item.contractDbId) === String(id))
  )
  if (c) {
    contract.value = c as StoredContract
  }
}

async function loadContract(_force = false) {
  loadLocalContract()
  if (contract.value) {
    loadingContract.value = false
  } else {
    loadingContract.value = true
  }

  try {
    // Only fetch the full list if cache is empty; otherwise fetch this single contract directly
    if (!contract.value) {
      const isAdmin = route.path.startsWith('/admin')
      const isManager = route.path.startsWith('/manager')
      const userId = (isAdmin || isManager) ? undefined : authState.user?.id
      await fetchContracts(userId).catch(() => {})
      loadLocalContract()
    }

    // Always refresh the single contract detail so amended documents and statuses are never stale
    const res = await fetch(`${apiBase}/contracts/${id}`, {
      headers: {
        'Accept': 'application/json',
        'Authorization': `Bearer ${authState.token}`,
      }
    })
    if (res.ok) {
      const json = await res.json()
      if (json.data) {
        contract.value = mapApiToContract(json.data)
        updateContractInCache(contract.value.id, contract.value)
      }
    }
  } catch {
    if (!contract.value) {
      contract.value = null
    }
  } finally {
    loadingContract.value = false
  }
}

const {
  state: executionState,
  loading: executionLoading,
  loadError: executionLoadError,
  load: loadExecution,
  submit: submitExecution,
  loadDraft: loadExecutionDraft,
} = useContractExecution(id)

const activeExecutionAction = ref<ExecutionAction | null>(null)
const currentExecution = computed(() => executionLoading.value || executionLoadError.value ? null : executionState.value)
const signedDocumentId = computed(() => {
  const docs = displayedContract.value?.docs ?? []
  const notarized = docs.find(d => d.category === 'notarized')
  if (notarized?.id) return notarized.id
  const primarySigned = docs.find(d => d.isPrimary || d.category === 'signed')
  return primarySigned?.id ?? null
})

const executionSubmitLabel = computed(() => {
  const stage = currentExecution.value?.stage
  const labels: Record<string, string> = {
    'SBSI Review': 'Submit SBSI Review',
    'Client Review': 'Submit Client Acceptance',
    'For Signing': 'Submit Signed PDF',
    'Signed': 'Submit Notarized PDF',
  }
  return stage && labels[stage] ? labels[stage] : 'Update Execution Status'
})

const isSignedContract = computed(() =>
  isContractSignedLocked(contract.value)
  || Boolean(currentExecution.value?.signed_document_id || currentExecution.value?.notarized_document_id),
)

function handleExecutionAction(act: ExecutionAction) {
  const exec = currentExecution.value
  if (!exec?.allowed[act === 'return' ? 'confirm' : act]) return

  const portal = route.path.split('/')[1] || 'sales'

  // For Signing submission opens the full-page signing workspace directly (supports both in-app signing and PDF upload)
  if (act === 'submit' && exec.stage === 'For Signing') {
    showWorkflowTracker.value = false
    router.push(`/${portal}/contracts/${id}/sign`)
    return
  }

  // Only execution stages that require a document submission (For Signing, Signed) redirect to the full-page review view
  if ((act === 'confirm' || act === 'return') && stageRequiresDocument(exec.pending?.stage ?? exec.stage)) {
    showWorkflowTracker.value = false
    const query = act === 'return' ? '?intent=return' : ''
    router.push(`/${portal}/contracts/${id}/execution-review${query}`)
    return
  }

  activeExecutionAction.value = act
}

async function onExecutionActionSaved() {
  activeExecutionAction.value = null
  success('Workflow updated')
  await refreshExecution()
}

function documentUrl(documentId?: string | null) {
  if (!documentId) return ''
  const portal = route.path.split('/')[1]
  return router.resolve(`/${portal}/contracts/${id}/documents/${documentId}`).href
}

async function refreshExecution() {
  invalidateContracts()
  invalidateRequests()
  await loadExecution()
  await Promise.all([
    loadContract(true),
    route.query.workflowMock ? Promise.resolve() : fetchWorkflowProgress(id, true),
  ])
}

const showRejectionModal = ref(false)

// AI Risk Assessment is advisory only: gateState.blocked is always false
// while the gate feature flag is off (HIGH_RISK_APPROVAL_GATE_ENABLED=false
// on contract-management), so this never prevents approval — it only
// carries risk_level for the flag/warning badge below. That badge is itself
// hidden entirely if the current user has turned off "AI Risk Assessment"
// in their own profile preferences.
const { gateState, loading: loadingHighRiskGate, saving: highRiskSaving, fetchGateState, recordDecision } = useHighRiskApproval()
const { preferences: aiPreferences, fetchPreferences: fetchAiPreferences } = useEmailPreferences()
const showHighRiskModal = ref(false)

const aiRiskAssessmentVisible = computed(() => aiPreferences.value.aiRiskAssessmentEnabled ?? true)

// Register SSE listener synchronously during setup so Vue binds unmount cleanup reliably
onDomainSync(['contracts', 'approvals', 'execution', 'documents', 'amendments', 'risk_assessment'], async (evt) => {
  const matchesCurrent =
    evt.contractId === null
    || String(evt.contractId) === String(id)
    || (contract.value?.contractDbId !== undefined && String(evt.contractId) === String(contract.value.contractDbId))
  if (!matchesCurrent && evt.action !== 'workflow_restarted') return
  await refreshExecution()
  if (contract.value) {
    await Promise.all([
      amendmentStore.fetchVersionHistory(contract.value.id, true),
      aiRiskAssessmentVisible.value ? fetchGateState(contract.value.id) : Promise.resolve(),
    ])
  }
})

onMounted(async () => {
  if (route.query.execution === '1') showWorkflowTracker.value = true
  // Amendment document editor drafts must never trigger direct Edit Contract mode.
  const staleAmendmentDraft = draft.active && draft.amendmentMode && draft.targetContractId === id
  if (staleAmendmentDraft) {
    clearDraft()
  }
  const returningFromEditor = draft.active && !draft.amendmentMode && draft.targetContractId === id
  if (returningFromEditor) {
    invalidateContracts()
  }
  await Promise.all([
    loadContract(returningFromEditor),
    loadExecution(),
    route.query.workflowMock ? Promise.resolve() : fetchWorkflowProgress(id),
    fetchAiPreferences(),
  ])
  if (contract.value) {
    await Promise.all([
      amendmentStore.fetchVersionHistory(contract.value.id, true),
      aiRiskAssessmentVisible.value ? fetchGateState(contract.value.id) : Promise.resolve(),
    ])
  }
  if (route.query.snapshotVersion && contract.value) {
    const snaps = amendmentStore.versionHistory.value[contract.value.id] || []
    const verNum = parseInt(route.query.snapshotVersion as string, 10)
    const found = snaps.find(s => s.version === verNum)
    if (found) {
      viewingSnapshotVersion.value = verNum
      viewingSnapshotDate.value = found.approvedDate
    }
  }
  if (contract.value && contract.value.approvalStatus === 'Rejected') {
    showRejectionModal.value = true
  }
  if (returningFromEditor && draft.returnEditMode && contract.value && contract.value.approvalStatus !== 'Approved') {
    startEdit()
    Object.assign(editForm, {
      businessPartner: draft.form.businessPartner,
      category:        draft.form.category,
      itemCode:        draft.form.itemCode,
      description:     draft.form.description,
      serialNo:        draft.form.serialNo,
      sbuNumber:       draft.form.sbuNumber,
      sbsiBranch:      draft.form.sbsiBranch,
      equipmentName:   draft.form.equipmentName,
      brand:           draft.form.brand,
      model:           draft.form.model,
      equipmentItems:  draft.form.equipmentItems && draft.form.equipmentItems.length > 0
        ? draft.form.equipmentItems.map(item => ({ ...item }))
        : [{ equipmentName: draft.form.equipmentName ?? '', brand: draft.form.brand ?? '', model: draft.form.model ?? '' }],
      region:          draft.form.region,
      startDate:       draft.form.startDate,
      endDate:         draft.form.endDate,
    })
    const serverDocs = contract.value.docs ?? []
    const serverIds = new Set(serverDocs.map(d => d.id).filter(Boolean))
    const extraDraftDocs = draft.docs.filter(d => !d.id || !serverIds.has(d.id))
    contractDocs.value = [...serverDocs, ...extraDraftDocs]
    draft.active = false
  } else {
    if (returningFromEditor) {
      draft.active = false
    }
    if (route.query.edit === '1' && contract.value && canManageDraft.value) {
      startEdit()
    }
  }
})

// ── Manager Actions ──────────────────────────────────────────────────────────

const showRejectInput  = ref(false)
const rejectReason     = ref('')
const actionInProgress = ref(false)

const showConfirm = ref(false)
const confirmTitle = ref('')
const confirmDesc = ref('')
const confirmAction = ref<(() => void) | null>(null)

function triggerApprove() {
  // US-023's mandatory high-risk approval gate is DISABLED for now — AI Risk
  // Assessment is advisory only (a flag/warning on the contract), and never
  // blocks the normal Approve flow. gateState.blocked is always false while
  // the backend feature flag (HIGH_RISK_APPROVAL_GATE_ENABLED) is off, so
  // this check is inert, but left in place (commented-out behavior below)
  // so the gate can be re-enabled later without rewriting this flow.
  //
  // if (gateState.value?.blocked) {
  //   showHighRiskModal.value = true
  //   return
  // }
  confirmTitle.value = 'Approve Contract'
  confirmDesc.value = 'Are you sure you want to approve this contract? This will change the status to Approved.'
  confirmAction.value = handleApprove
  showConfirm.value = true
}

async function handleHighRiskDecision(decision: 'approved' | 'rejected', rationale: string) {
  if (!contract.value) return
  const result = await recordDecision(contract.value.id, decision, rationale)
  if (!result.ok) {
    error('Failed to record decision', result.message ?? 'Something went wrong.')
    return
  }
  showHighRiskModal.value = false
  if (decision === 'approved') {
    success('High-risk approval recorded', 'You can now approve the contract.')
    // Proceed straight to the normal approve confirmation now that the gate is clear.
    confirmTitle.value = 'Approve Contract'
    confirmDesc.value = 'Are you sure you want to approve this contract? This will change the status to Approved.'
    confirmAction.value = handleApprove
    showConfirm.value = true
  } else {
    success('Decision recorded', 'The high-risk approval was recorded as rejected.')
  }
}

function triggerReject() {
  if (!rejectReason.value.trim()) return
  confirmTitle.value = 'Reject Contract'
  confirmDesc.value = 'Are you sure you want to reject this contract? This will mark it as Rejected.'
  confirmAction.value = confirmReject
  showConfirm.value = true
}

const hasPdfDoc = computed(() =>
  isEditing.value
    ? contractDocs.value.some(d => d.type === 'pdf' && !!d.id && d.uploadStatus !== 'error')
    : (contract.value?.docs ?? []).some(d => d.type === 'pdf' && d.uploadStatus !== 'error')
)

function handleGenerateFromDraft() {
  if (!contract.value) return
  const source = isEditing.value ? editForm : contract.value
  const docs = isEditing.value ? contractDocs.value : contract.value.docs
  const draftRole = route.path.startsWith('/admin') ? 'admin' : route.path.startsWith('/manager') ? 'manager' : 'sales'
  if (draft.targetContractId !== id) {
    setGeneratedDoc(null)
  }
  saveDraft(
    {
      businessPartner: source.businessPartner,
      category:        source.category,
      itemCode:        source.itemCode,
      description:     source.description,
      serialNo:        source.serialNo,
      sbuNumber:       source.sbuNumber ?? '',
      sbsiBranch:      source.sbsiBranch ?? '',
      equipmentName:   source.equipmentName ?? '',
      brand:           source.brand ?? '',
      model:           source.model ?? '',
      equipmentItems:  (source.equipmentItems ?? []).map(item => ({ ...item })),
      region:          source.region,
      startDate:       source.startDate,
      endDate:         source.endDate,
    },
    docs,
    draftRole,
    {
      targetContractId: id,
      targetContractDbId: contract.value.contractDbId,
      returnPath: route.path,
      returnEditMode: isEditing.value,
    },
  )
  router.push(`/${draftRole}/contracts/editor`)
}

function triggerSubmitDraft() {
  if (!hasPdfDoc.value) {
    error('Draft PDF required', 'Upload or generate a contract PDF before submitting this draft.')
    return
  }
  confirmTitle.value = 'Submit Draft for Approval'
  confirmDesc.value = 'Ready to submit this draft? It will move to Pending and route through the contract approval workflow.'
  confirmAction.value = handleSubmitDraft
  showConfirm.value = true
}

async function handleSubmitDraft() {
  if (!contract.value || actionInProgress.value) return
  showConfirm.value = false
  actionInProgress.value = true
  try {
    const res = await fetch(`${apiBase}/contracts/${id}/submit-draft`, {
      method: 'POST',
      headers: {
        'Accept': 'application/json',
        'Authorization': `Bearer ${authState.token}`,
      },
    })
    const data = await res.json()
    if (!res.ok) {
      error('Failed to submit draft', data.message ?? 'Something went wrong.')
      return
    }
    const updated = mapApiToContract(data.data)
    contract.value = updated
    updateContractInCache(id, updated)
    invalidateContracts()
    invalidateRequests()
    success('Draft submitted', `${updated.businessPartner}'s contract is now Pending approval.`)
    await router.push(backPath.value)
  } catch {
    error('Network error', 'Could not reach the server. Please try again.')
  } finally {
    actionInProgress.value = false
  }
}

async function handleApprove() {
  if (!contract.value || actionInProgress.value) return
  showConfirm.value = false
  actionInProgress.value = true
  try {
    if (myTasks.value.length === 1) {
      await decide(id, myTasks.value[0].id, 'approved')
      success('Contract approved', `${contract.value.businessPartner}'s contract approval has been recorded.`)
      await Promise.all([
        loadContract(),
        refreshExecution(),
        contract.value ? amendmentStore.fetchVersionHistory(contract.value.id, true) : Promise.resolve(),
      ])
      return
    }

    const res = await fetch(`${apiBase}/contracts/${id}/status`, {
      method: 'PATCH',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'Authorization': `Bearer ${authState.token}`,
      },
      body: JSON.stringify({ approval_status: 'Approved', workflow_status: 'SBSI Review' }),
    })
    const data = await res.json()
    if (!res.ok) {
      // Inert while HIGH_RISK_APPROVAL_GATE_ENABLED is off on the backend
      // (the backend never returns requires_high_risk_approval in that
      // state). Left in place so the gate can be re-enabled later without
      // rewriting this handler.
      if (res.status === 422 && data.requires_high_risk_approval) {
        await fetchGateState(contract.value.id)
        showHighRiskModal.value = true
        return
      }
      error('Failed to approve', data.message ?? 'Something went wrong.')
      return
    }

    updateContractInCache(id, mapApiToContract(data.data))
    success('Contract approved', `${contract.value.businessPartner}'s contract has been approved.`)
    loadLocalContract()
    if (contract.value) {
      await amendmentStore.fetchVersionHistory(contract.value.id, true)
    }
  } catch (err) {
    error('Failed to approve', err instanceof Error ? err.message : 'Could not reach the server. Please try again.')
  } finally {
    actionInProgress.value = false
  }
}

function handleToggleReject() {
  showRejectInput.value = !showRejectInput.value
  if (!showRejectInput.value) rejectReason.value = ''
}

async function confirmReject() {
  if (!contract.value || !rejectReason.value.trim() || actionInProgress.value) return
  showConfirm.value = false
  actionInProgress.value = true
  try {
    if (myTasks.value.length === 1) {
      await decide(id, myTasks.value[0].id, 'rejected', rejectReason.value.trim())
      success('Contract rejected', `${contract.value.businessPartner}'s contract has been rejected.`)
      showRejectInput.value = false
      rejectReason.value = ''
      await refreshExecution()
      return
    }

    const res = await fetch(`${apiBase}/contracts/${id}/status`, {
      method: 'PATCH',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'Authorization': `Bearer ${authState.token}`,
      },
      body: JSON.stringify({ approval_status: 'Rejected', rejection_reason: rejectReason.value.trim() }),
    })
    const data = await res.json()
    if (!res.ok) { error('Failed to reject', data.message ?? 'Something went wrong.'); return }

    updateContractInCache(id, mapApiToContract(data.data))
    success('Contract rejected', `${contract.value.businessPartner}'s contract has been rejected.`)
    showRejectInput.value = false
    rejectReason.value = ''
    loadLocalContract()
  } catch (err) {
    error('Failed to reject', err instanceof Error ? err.message : 'Could not reach the server. Please try again.')
  } finally {
    actionInProgress.value = false
  }
}

// ── Inline edit state ────────────────────────────────────────────────────────

const isEditing = ref(false)

const editForm = reactive({
  businessPartner: '',
  category:        '',
  itemCode:        '',
  description:     '',
  serialNo:        '',
  sbuNumber:       '',
  sbsiBranch:      '',
  equipmentName:   '',
  brand:           '',
  model:           '',
  equipmentItems:  [createEmptyEquipmentRow()] as EquipmentItem[],
  region:          '' as ContractRegion | '',
  startDate:       '',
  endDate:         '',
  workflowStatus:  '' as ContractWorkflowStatus | '',
})

const touched = reactive<Record<string, boolean>>({
  businessPartner: false,
  category:        false,
  itemCode:        false,
  description:     false,
  serialNo:        false,
  sbuNumber:       false,
  sbsiBranch:      false,
  equipmentName:   false,
  brand:           false,
  model:           false,
  region:          false,
  startDate:       false,
  endDate:         false,
})

const dateError = computed(() =>
  touched.startDate && touched.endDate && editForm.startDate && editForm.endDate
    ? editForm.endDate <= editForm.startDate ? 'End date must be after start date.' : ''
    : ''
)

const isFormValid = computed(() =>
  !!editForm.businessPartner &&
  !!editForm.category &&
  !!(editForm.equipmentItems[0]?.itemCode || editForm.itemCode) &&
  !!(editForm.equipmentItems[0]?.description || editForm.description) &&
  !!(editForm.equipmentItems[0]?.serialNo || editForm.serialNo) &&
  !!(editForm.equipmentItems[0]?.sbuNumber || editForm.sbuNumber) &&
  !!editForm.region &&
  !!editForm.startDate &&
  !!editForm.endDate &&
  !dateError.value
)

const contractDocs = ref<UploadedDoc[]>([])
const isUploadingOrScanFailed = computed(() => {
  return contractDocs.value.some(d => d.uploadStatus === 'uploading' || d.uploadStatus === 'scanning' || d.uploadStatus === 'error')
})

function startEdit() {
  if (!contract.value || !canManageDraft.value) return
  Object.assign(editForm, {
    businessPartner: contract.value.businessPartner,
    category:        contract.value.category,
    itemCode:        contract.value.itemCode,
    description:     contract.value.description,
    serialNo:        contract.value.serialNo,
    sbuNumber:       contract.value.sbuNumber ?? '',
    sbsiBranch:      contract.value.sbsiBranch ?? '',
    equipmentName:   contract.value.equipmentName ?? '',
    brand:           contract.value.brand ?? '',
    model:           contract.value.model ?? '',
    equipmentItems:  contract.value.equipmentItems && contract.value.equipmentItems.length > 0
      ? contract.value.equipmentItems.map((item, idx) => ({
          ...item,
          itemCode: item.itemCode || (idx === 0 ? contract.value!.itemCode : ''),
          description: item.description || (idx === 0 ? contract.value!.description : ''),
          serialNo: item.serialNo || (idx === 0 ? contract.value!.serialNo : ''),
          sbuNumber: item.sbuNumber || (idx === 0 ? (contract.value!.sbuNumber ?? '') : ''),
          lockedFields: item.lockedFields ? [...item.lockedFields] : undefined,
        }))
      : [{
          itemCode: contract.value.itemCode ?? '',
          description: contract.value.description ?? '',
          serialNo: contract.value.serialNo ?? '',
          sbuNumber: contract.value.sbuNumber ?? '',
          equipmentName: contract.value.equipmentName ?? '',
          brand: contract.value.brand ?? '',
          model: contract.value.model ?? '',
          fromPrs: false,
          lockedFields: [],
        }],
    region:          contract.value.region,
    startDate:       contract.value.startDate,
    endDate:         contract.value.endDate,
    workflowStatus:  contract.value.workflowStatus ?? '',
  })
  contractDocs.value = [...contract.value.docs]
  Object.keys(touched).forEach(k => (touched[k] = false))
  isEditing.value = true
}

function handleRenewAsDraft() {
  if (!contract.value) return
  const c = contract.value
  const draftRole: 'sales' | 'manager' | 'admin' = route.path.startsWith('/admin')
    ? 'admin'
    : route.path.startsWith('/manager')
    ? 'manager'
    : 'sales'

  setGeneratedDoc(null)
  saveDraft(
    {
      businessPartner: c.businessPartner,
      category: c.category,
      itemCode: c.itemCode,
      description: c.description,
      serialNo: c.serialNo,
      sbuNumber: c.sbuNumber ?? '',
      sbsiBranch: c.sbsiBranch ?? '',
      equipmentName: c.equipmentName ?? '',
      brand: c.brand ?? '',
      model: c.model ?? '',
      equipmentItems: (c.equipmentItems && c.equipmentItems.length > 0
        ? c.equipmentItems
        : [{
            itemCode: c.itemCode,
            description: c.description,
            serialNo: c.serialNo,
            sbuNumber: c.sbuNumber ?? '',
            equipmentName: c.equipmentName ?? '',
            brand: c.brand ?? '',
            model: c.model ?? '',
            fromPrs: false,
            lockedFields: [],
          }]
      ).map(item => ({
        ...item,
        lockedFields: item.lockedFields ? [...item.lockedFields] : undefined,
      })),
      region: c.region,
      startDate: '',
      endDate: '',
      prsActivityId: '',
    },
    [],
    draftRole,
  )
  router.push(`${backPath.value}/new`)
}

function cancelEdit() {
  isEditing.value = false
}

function triggerSaveEdit() {
  Object.keys(touched).forEach(k => (touched[k] = true))
  if (!isFormValid.value) return
  if (contract.value?.approvalStatus === 'Draft' && !hasPdfDoc.value) {
    error('Draft PDF required', 'Upload or generate a contract PDF before saving this draft.')
    return
  }
  confirmTitle.value = 'Save Contract Changes'
  confirmDesc.value = 'Are you sure you want to apply these changes to the contract? This action will update the contract details in the system.'
  confirmAction.value = confirmSaveEdit
  showConfirm.value = true
}

async function confirmSaveEdit() {
  showConfirm.value = false
  savingEdit.value = true
  try {
    const firstItem = editForm.equipmentItems[0]
    const payload: Record<string, unknown> = {
      bp_name:       editForm.businessPartner,
      category:      editForm.category,
      item_code:     String(firstItem?.itemCode || editForm.itemCode || '').trim(),
      description:   String(firstItem?.description || editForm.description || '').trim(),
      serial_number: String(firstItem?.serialNo || editForm.serialNo || '').trim(),
      sbu_number:    String(firstItem?.sbuNumber || editForm.sbuNumber || '').trim(),
      sbsi_branch:   editForm.sbsiBranch || null,
      equipment_name: String(firstItem?.equipmentName || '').trim() || null,
      brand:         String(firstItem?.brand || '').trim() || null,
      model:         String(firstItem?.model || '').trim() || null,
      equipment_items: serializeEquipmentItemsForApi(editForm.equipmentItems)
        .filter(item => item.item_code || item.description || item.serial_number || item.sbu_number || item.equipment_name || item.brand || item.model),
      region:        editForm.region,
      start_date:    editForm.startDate,
      end_date:      editForm.endDate,
      document_ids:  contractDocs.value.filter(d => d.id).map(d => d.id),
    }
    if (!contract.value?.executionRequired && (isManager.value || isOwner.value)) {
      payload.workflow_status = editForm.workflowStatus || null
    }

    const res = await fetch(`${apiBase}/contracts/${id}`, {
      method: 'PUT',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'Authorization': `Bearer ${authState.token}`,
      },
      body: JSON.stringify(payload),
    })

    const data = await res.json()

    if (!res.ok) {
      error('Failed to save', data.message ?? 'Something went wrong.')
      return
    }

    contract.value = mapApiToContract(data.data)
    updateContractInCache(id, contract.value)
    isEditing.value = false
    success('Contract updated', 'Changes have been saved.')
  } catch {
    error('Network error', 'Could not reach the server. Please try again.')
  } finally {
    savingEdit.value = false
  }
}

const showNudgeDialog = ref(false)
const sendingNudge = ref(false)

async function handleNotifyStep(remark: string) {
  if (sendingNudge.value) return
  sendingNudge.value = true
  try {
    const endpoint = isEngineRouted.value ? 'notify-step' : 'notify-manager'
    const res = await fetch(`${apiBase}/contracts/${id}/${endpoint}`, {
      method: 'POST',
      headers: {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
        'Authorization': `Bearer ${authState.token}`,
      },
      body: JSON.stringify(remark ? { remark } : {}),
    })
    const data = await res.json()
    if (!res.ok) {
      if (res.status === 429) {
        error('Action limited', data.message ?? 'Already notified, please wait.')
      } else {
        error('Failed to notify', data.message ?? 'Something went wrong.')
      }
      return
    }
    showNudgeDialog.value = false
    const targetDesc = data.targetRoles ?? 'Manager'
    success('Notified', data.message ?? `${targetDesc} has been notified.`)
  } catch {
    error('Network error', 'Could not reach the server.')
  } finally {
    sendingNudge.value = false
  }
}

// ── Version History & Amendments ─────────────────────────────────────────────
const showHistoryDrawer = ref(false)
const expandedVersion = ref<number | null>(null)
const loadingVersionHistory = computed(() =>
  contract.value ? Boolean(amendmentStore.loadingVersionHistory.value[contract.value.id]) : false
)

async function openHistoryDrawer() {
  showHistoryDrawer.value = true
  if (!contract.value) return
  await Promise.all([
    loadContract(),
    amendmentStore.fetchVersionHistory(contract.value.id, true),
  ])
}

watch(
  () => notifications.value[0]?.id,
  (newTopId, oldTopId) => {
    if (!newTopId || newTopId === oldTopId || !contract.value) return
    const latest = notifications.value[0]
    if (!latest) return
    const matchesContract =
      latest.contractId === null ||
      String(latest.contractId) === contract.value.id ||
      (contract.value.contractDbId !== undefined && String(latest.contractId) === String(contract.value.contractDbId))
    if (matchesContract && (latest.type === 'contract' || latest.notifType?.includes('amendment') || latest.notifType?.includes('contract'))) {
      void loadContract()
      void amendmentStore.fetchVersionHistory(contract.value.id, true)
    }
  }
)

function selectSnapshot(version: number, date: string) {
  viewingSnapshotVersion.value = version
  viewingSnapshotDate.value = date
  showHistoryDrawer.value = false
  router.replace({ query: { ...route.query, snapshotVersion: String(version) } })
}

function clearSnapshotMode(openHistory = true) {
  viewingSnapshotVersion.value = null
  viewingSnapshotDate.value = ''
  showHistoryDrawer.value = openHistory
  router.replace({ query: { ...route.query, snapshotVersion: undefined } })
}

const snapshotComparison = computed(() => {
  if (viewingSnapshotVersion.value === null || !displayedContract.value || !contract.value) return null
  return compareSnapshotToCurrent(displayedContract.value, contract.value)
})

const historicalSnapshots = computed(() => {
  if (!contract.value) return []
  const snaps = amendmentStore.versionHistory.value[contract.value.id] || []
  return [...snaps].sort((a, b) => b.version - a.version)
})

const activeVersion = computed(() => {
  if (!contract.value) return 1
  return amendmentStore.getContractActiveVersion(contract.value.id)
})

function toggleVersionExpand(ver: number) {
  if (expandedVersion.value === ver) {
    expandedVersion.value = null
  } else {
    expandedVersion.value = ver
  }
}

function handleEditClick() {
  if (contract.value?.approvalStatus === 'Approved') {
    if (isSignedContract.value) {
      error('Amendments Locked', 'Amendments are locked because this contract is already signed.')
      return
    }
    let rolePrefix = '/sales'
    if (route.path.startsWith('/admin')) rolePrefix = '/admin'
    else if (route.path.startsWith('/manager')) rolePrefix = '/manager'
    router.push(`${rolePrefix}/contracts/${id}/amend`)
  } else if (canManageDraft.value) {
    startEdit()
  }
}

function getVersionDiff(snap: any) {
  if (!contract.value) return { hasBaseline: false, fields: [], docs: { added: [], removed: [], currentEmpty: true } }
  const allSnaps = amendmentStore.versionHistory.value[contract.value.id] || []
  return computeVersionDiff(snap, allSnaps, activeVersion.value)
}

const activeSnapForDiff = computed(() => {
  if (!contract.value) return null
  return {
    version: activeVersion.value,
    businessPartner: contract.value.businessPartner,
    category: contract.value.category,
    itemCode: contract.value.itemCode,
    description: contract.value.description,
    serialNo: contract.value.serialNo,
    sbuNumber: contract.value.sbuNumber || '',
    region: contract.value.region,
    startDate: contract.value.startDate,
    endDate: contract.value.endDate,
    docs: contract.value.docs ?? [],
    reason: 'Active details shown on main contract page.'
  }
})
</script>

<template>
  <div class="p-8 space-y-6">

    <!-- Loading state -->
    <div v-if="loadingContract" class="space-y-6">
      <!-- Header Skeleton -->
      <div class="flex flex-col md:flex-row md:items-end justify-between gap-6">
        <div class="flex items-start gap-4">
          <div class="w-10 h-10 bg-black/5 animate-pulse rounded-lg shrink-0"></div>
          <div>
            <div class="flex items-center gap-3 mb-1">
              <div class="w-9 h-9 bg-black/5 animate-pulse rounded-lg"></div>
              <div class="h-6 w-64 bg-black/5 animate-pulse rounded"></div>
            </div>
            <div class="h-4 w-40 bg-black/5 animate-pulse rounded mt-2"></div>
            <div class="flex gap-2 mt-3">
              <div class="h-6 w-16 bg-black/5 animate-pulse rounded-full"></div>
              <div class="h-6 w-24 bg-black/5 animate-pulse rounded-full"></div>
            </div>
          </div>
        </div>
        <div class="h-10 w-32 bg-black/5 animate-pulse rounded-lg"></div>
      </div>
      
      <!-- Contract Info Skeleton -->
      <div class="bg-white rounded-xl border border-black/[0.08] shadow-sm p-8 space-y-5">
        <div class="h-3 w-32 bg-black/5 animate-pulse rounded"></div>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
          <div v-for="i in 3" :key="i" class="space-y-2">
            <div class="h-3 w-20 bg-black/5 animate-pulse rounded"></div>
            <div class="h-4 w-40 bg-black/5 animate-pulse rounded"></div>
          </div>
        </div>
      </div>
      
      <!-- Item Details Skeleton -->
      <div class="bg-white rounded-xl border border-black/[0.08] shadow-sm p-8 space-y-5">
        <div class="h-3 w-32 bg-black/5 animate-pulse rounded"></div>
        <div class="h-10 w-full bg-black/5 animate-pulse rounded"></div>
      </div>

      <!-- Schedule & Location Skeleton -->
      <div class="bg-white rounded-xl border border-black/[0.08] shadow-sm p-8 space-y-5">
        <div class="h-3 w-32 bg-black/5 animate-pulse rounded"></div>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
          <div v-for="i in 3" :key="i" class="space-y-2">
            <div class="h-3 w-20 bg-black/5 animate-pulse rounded"></div>
            <div class="h-4 w-40 bg-black/5 animate-pulse rounded"></div>
          </div>
        </div>
      </div>
      
      <!-- Documents Section Skeleton -->
      <div class="bg-white rounded-xl border border-black/[0.08] shadow-sm p-8 space-y-5">
        <div class="h-3 w-32 bg-black/5 animate-pulse rounded"></div>
        <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
          <div v-for="i in 2" :key="i" class="h-20 w-full bg-black/5 animate-pulse rounded-lg"></div>
        </div>
      </div>
    </div>

    <!-- Not-found state -->
    <div v-else-if="!contract"
      class="flex flex-col items-center gap-3 py-24 text-black/30">
      <FileX class="w-12 h-12" />
      <p class="text-base font-semibold">Contract not found</p>
      <p class="text-sm text-black/25">The contract may have been deleted or the ID is invalid.</p>
      <Button variant="outline" @click="router.push(backPath)"
        class="mt-2 h-9 px-5 text-sm border-black/15 text-black/60 hover:text-black">
        Back to Contracts
      </Button>
    </div>

    <template v-else>
      <!-- Historical Snapshot Warning Banner -->
      <div v-if="viewingSnapshotVersion !== null"
        class="bg-amber-50 border border-amber-200 rounded-xl p-4 space-y-3 shadow-sm font-poppins animate-in fade-in slide-in-from-top-4 duration-300">
        <div class="flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
          <div class="flex items-center gap-3">
            <div class="p-2 bg-amber-100/80 rounded-lg text-amber-800 flex items-center justify-center shrink-0">
              <Clock class="w-5 h-5 text-amber-600" />
            </div>
            <div>
              <h4 class="text-sm font-bold text-amber-900">Viewing Historical Snapshot (Version {{ viewingSnapshotVersion }})</h4>
              <p class="text-xs font-montserrat text-amber-700/85 mt-0.5">
                Read-only archived version approved on {{ viewingSnapshotDate }} — outdated fields and document differences vs Version {{ activeVersion }} are shown below.
              </p>
            </div>
          </div>
          <div class="flex items-center gap-2 shrink-0 self-start sm:self-center">
            <button
              type="button"
              @click="clearSnapshotMode(true)"
              class="px-4 py-2 bg-white hover:bg-amber-100/40 border border-amber-300 text-amber-950 font-semibold text-xs rounded-lg shadow-sm transition-all duration-200"
            >
              Back to Version History
            </button>
          </div>
        </div>
        <div v-if="snapshotComparison && (snapshotComparison.outdatedFields.length || snapshotComparison.addedInCurrentDocs.length || snapshotComparison.removedFromCurrentDocs.length || snapshotComparison.missingDocsInSnapshot || snapshotComparison.missingStorageDocs.length)"
          class="rounded-lg border border-amber-200/80 bg-white/80 p-3 text-xs space-y-1.5">
          <p class="font-semibold text-amber-900 text-[11px] uppercase tracking-wider">Outdated / Missing Compared to Version {{ activeVersion }}</p>
          <div v-for="f in snapshotComparison.outdatedFields" :key="f.field" class="flex flex-wrap items-baseline gap-1.5 text-slate-700">
            <span class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-900 font-semibold text-[10px]">Outdated</span>
            <span class="font-semibold">{{ f.field }}:</span>
            <span class="line-through text-red-600">{{ f.old }}</span>
            <span>-></span>
            <span class="font-semibold text-emerald-700">{{ f.new }}</span>
          </div>
          <p v-for="docName in snapshotComparison.addedInCurrentDocs" :key="`cur-${docName}`" class="text-slate-700">
            <span class="px-1.5 py-0.5 rounded bg-sky-100 text-sky-900 font-semibold text-[10px] mr-1.5">Missing Here</span>
            Added later in current contract: <span class="font-medium">{{ docName }}</span>
          </p>
          <p v-for="docName in snapshotComparison.removedFromCurrentDocs" :key="`rem-${docName}`" class="text-slate-700">
            <span class="px-1.5 py-0.5 rounded bg-rose-100 text-rose-800 font-semibold text-[10px] mr-1.5">Removed Later</span>
            No longer in current contract: <span class="font-medium">{{ docName }}</span>
          </p>
          <p v-if="snapshotComparison.missingDocsInSnapshot" class="text-amber-800">
            <span class="px-1.5 py-0.5 rounded bg-amber-100 text-amber-900 font-semibold text-[10px] mr-1.5">Missing</span>
            No documents were attached in this version.
          </p>
          <p v-for="docName in snapshotComparison.missingStorageDocs" :key="`stor-${docName}`" class="text-red-700">
            <span class="px-1.5 py-0.5 rounded bg-red-100 text-red-800 font-semibold text-[10px] mr-1.5">File Missing</span>
            Stored file unavailable on disk: <span class="font-medium">{{ docName }}</span>
          </p>
        </div>
      </div>

      <ContractDetailHeader
        v-if="displayedContract"
        :contract="displayedContract"
        :days="days"
        :is-editing="isEditing"
        :saving="savingEdit"
        :action-in-progress="actionInProgress"
        :is-manager="isManager"
        :show-reject-input="showRejectInput"
        :reject-reason-valid="rejectReason.trim().length > 0"
        :disabled="isUploadingOrScanFailed"
        :is-snapshot="viewingSnapshotVersion !== null"
        :risk-level="aiRiskAssessmentVisible ? (gateState?.riskLevel ?? null) : null"
        :is-risk-loading="aiRiskAssessmentVisible && loadingHighRiskGate"
        :approval-locked="false"
        :nudge-label="nudgeLabel"
        :is-engine-routed="isEngineRouted"
        :has-actionable-task="myTasks.length === 1"
        :execution-state="currentExecution"
        :execution-submit-label="executionSubmitLabel"
        :can-generate-contract="canUseContractGenerator"
        :can-edit-draft="canManageDraft"
        :can-submit-draft="canManageDraft"
        :amendment-locked="isSignedContract || isExpiredLocked"
        :expired-locked="isExpiredLocked"
        :can-renew-draft="canRenewDraft"
        @back="viewingSnapshotVersion !== null ? clearSnapshotMode(true) : router.push(backPath)"
        @edit="handleEditClick"
        @renew-draft="handleRenewAsDraft"
        @execution-action="handleExecutionAction"
        @open-history="openHistoryDrawer"
        @save="triggerSaveEdit"
        @cancel="cancelEdit"
        @notify-step="showNudgeDialog = true"
        @submit-draft="triggerSubmitDraft"
        @generate-contract="handleGenerateFromDraft"
        @approve="triggerApprove"
        @toggle-reject="handleToggleReject"
        @confirm-reject="triggerReject"
        @open-risk-assessment="router.push(riskAssessmentPath)"
        @open-workflow-tracker="showWorkflowTracker = true"
      />

      <!-- Rejection input (manager rejecting) -->
      <div v-if="showRejectInput" class="bg-white rounded-lg border border-black/8 shadow-sm p-6">
        <h2 class="text-xs font-semibold text-black/40 uppercase tracking-widest mb-4">Rejection Reason</h2>
        <label class="text-xs font-semibold text-red-600/80 block mb-1.5">
          Reason <span class="text-red-500">*</span>
        </label>
        <textarea v-model="rejectReason" rows="3" placeholder="Provide a reason for rejection..."
          class="w-full rounded-lg border border-red-200 bg-white px-3 py-2 text-sm placeholder:text-black/25 focus:border-red-400 focus:outline-none focus:ring-2 focus:ring-red-200/15 transition resize-none" />
      </div>

      <!-- Rejection reason display (already rejected) -->
      <div v-else-if="contract.approvalStatus === 'Rejected'"
        class="bg-white rounded-lg border border-red-100 shadow-sm p-6 flex items-center justify-between gap-3">
        <div class="flex items-center gap-3">
          <AlertCircle class="w-5 h-5 text-red-500 shrink-0" />
          <div>
            <span class="text-sm font-semibold text-red-600 block">Contract Rejected</span>
            <span class="text-xs text-red-500/80 mt-0.5 block">This contract was rejected by the manager.</span>
          </div>
        </div>
        <Button variant="outline" @click="showRejectionModal = true" class="h-9 text-xs border-red-200 text-red-600 hover:bg-red-50 hover:text-red-700">
          View Rejection Reason
        </Button>
      </div>

      <InternalApprovalActions v-if="!viewingSnapshotVersion && !isEditing && myTasks.length > 1" :tasks="myTasks"
        :save="(task, outcome, reason) => decide(id, task, outcome, reason)" @changed="refreshExecution" />

      <!-- Expired Read-Only Banner -->
      <div
        v-if="!viewingSnapshotVersion && !isEditing && isExpiredLocked"
        class="bg-red-50/70 rounded-xl border border-red-200 px-5 py-4 flex flex-wrap items-center justify-between gap-3"
      >
        <div class="flex items-center gap-3">
          <Lock class="w-4 h-4 text-red-600 shrink-0" />
          <div>
            <p class="text-sm font-semibold text-red-700">Expired — Read-Only</p>
            <p class="text-xs text-red-600/85 font-montserrat">
              This contract has passed its end date and can no longer be edited, approved, or updated. Use Renew as Draft to start a new contract with updated dates and a fresh document.
            </p>
          </div>
        </div>
      </div>

      <ApprovalEscalationBar
        v-if="!viewingSnapshotVersion && !isEditing && isEngine && canEscalateApproval && escalatableTasks.length"
        :contract-id="id"
        :tasks="escalatableTasks"
        @escalated="fetchWorkflowProgress(id)"
      />

      <DocumentIntegrityBadge
        v-if="!viewingSnapshotVersion && !isEditing && signedDocumentId"
        :document-id="signedDocumentId"
        variant="banner"
      />

      <ContractInfoSection
        v-if="displayedContract"
        :contract="displayedContract"
        :is-editing="isEditing"
        :edit-form="editForm"
        :touched="touched"
        :date-error="dateError"
        :is-manager="isManager"
        :is-owner="isOwner"
        :is-approved="contract.approvalStatus === 'Approved'"
      />
      <SermsExpenseSummarySection
        v-if="displayedContract?.supportingExpenseSummary"
        :summary="displayedContract.supportingExpenseSummary"
        :source-system="displayedContract.sourceSystem"
        :source-reference-id="displayedContract.sourceReferenceId"
      />
      <ContractDocumentsSection
        v-if="displayedContract"
        :docs="isEditing ? contractDocs : displayedContract.docs"
        :is-editing="isEditing"
        :snapshot-version="viewingSnapshotVersion"
        :contract-db-id="displayedContract.contractDbId"
        :is-draft="displayedContract.approvalStatus === 'Draft' && !viewingSnapshotVersion"
        @update:docs="contractDocs = $event"
      />
    </template>

    <ConfirmationDialog
      v-model:open="showConfirm"
      :title="confirmTitle"
      :description="confirmDesc"
      confirm-label="Confirm"
      variant="default"
      :loading="actionInProgress || savingEdit"
      @confirm="confirmAction ? confirmAction() : undefined"
    />

    <WorkflowTrackerModal
      v-model:open="showWorkflowTracker"
      :workflow="workflowTracker"
      :status="workflowTrackerStatus"
      :on-retry="handleWorkflowRetry"
      :initial-tab="route.query.execution === '1' || contract?.approvalStatus === 'Approved' ? 'execution' : 'approval'"
      :execution-state="currentExecution"
      :execution-submit-label="executionSubmitLabel"
      @execution-action="handleExecutionAction"
    >
      <template v-if="!viewingSnapshotVersion && !isEditing" #execution-details>
        <ContractExecutionSection
          embedded
          :contract-id="id"
          :state="currentExecution"
          :loading="executionLoading"
          :load-error="executionLoadError"
          :submit-label="executionSubmitLabel"
          @execution-action="handleExecutionAction"
          @retry="loadExecution"
        />
      </template>
    </WorkflowTrackerModal>

    <ExecutionActionDialog
      v-if="activeExecutionAction && currentExecution"
      :contract-id="id"
      :action="activeExecutionAction"
      :execution="currentExecution"
      :save="submitExecution"
      :load-draft="loadExecutionDraft"
      :draft-url="documentUrl(currentExecution.draft_document_id)"
      @close="activeExecutionAction = null"
      @saved="onExecutionActionSaved"
      @refresh="refreshExecution"
    />

    <RejectionReasonModal
      v-if="contract"
      v-model:open="showRejectionModal"
      :reason="contract.rejectionReason || ''"
    />

    <HighRiskApprovalModal
      v-model:open="showHighRiskModal"
      :risk-level="gateState?.riskLevel ?? null"
      :saving="highRiskSaving"
      @submit="handleHighRiskDecision"
    />

    <NudgeApproverDialog
      v-model:open="showNudgeDialog"
      :nudge-label="nudgeLabel"
      :target-roles="currentStepRoles"
      :sending="sendingNudge"
      @confirm="handleNotifyStep"
    />

    <VersionHistoryDrawer
      :open="showHistoryDrawer"
      :loading="loadingVersionHistory"
      :snapshots="historicalSnapshots"
      :active-version="activeVersion"
      :active-snap-for-diff="activeSnapForDiff"
      :expanded-version="expandedVersion"
      :get-version-diff="getVersionDiff"
      @close="showHistoryDrawer = false"
      @toggle="toggleVersionExpand"
      @view-snapshot="(ver, date) => selectSnapshot(ver, date)"
    />
  </div>
</template>
