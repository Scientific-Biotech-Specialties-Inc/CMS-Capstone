<script setup lang="ts">
import { computed, onMounted, onUnmounted, ref, watch } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { AlertCircle, ArrowLeft } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import ConfirmationDialog from '@/components/shared/ConfirmationDialog.vue'
import { useToast } from '@/composables/useToast'
import { useApiCache } from '@/composables/useApiCache'
import {
  ExecutionSubmitError,
  nextExecutionStage,
  stageRequiresDocument,
  useContractExecution,
} from '@/composables/useContractExecution'
import ExecutionReviewHeader, { type ExecutionReviewDocItem } from './ExecutionReviewHeader.vue'
import ExecutionReviewViewer from './ExecutionReviewViewer.vue'
import ReturnSubmissionDialog from './ReturnSubmissionDialog.vue'

const route = useRoute()
const router = useRouter()
const { success, error: toastError } = useToast()
const { state: cacheState, fetchContracts, invalidateContracts, invalidateRequests } = useApiCache()

const contractId = route.params.id as string
const portal = computed(() => {
  if (route.path.startsWith('/admin')) return 'admin'
  if (route.path.startsWith('/manager')) return 'manager'
  return 'sales'
})
const backUrl = computed(() => `/${portal.value}/contracts/${contractId}`)

const { state: execution, loading: loadingExecution, loadError: executionError, load, submit, loadDraft } = useContractExecution(contractId)

const contract = computed(() => cacheState.contracts?.find(c => String(c.id) === String(contractId)))

const activeDocId = ref('')
const pdfUrl = ref('')
const loadingPdf = ref(false)
const pdfLoadError = ref('')
const showConfirmDialog = ref(false)
const showReturnDialog = ref(false)
const submitting = ref(false)
const operationId = ref(crypto.randomUUID())

function formatBytes(bytes?: number | null): string {
  if (!bytes || bytes <= 0) return ''
  return bytes >= 1024 * 1024
    ? `${(bytes / (1024 * 1024)).toFixed(2)} MB`
    : `${Math.max(1, Math.round(bytes / 1024))} KB`
}

const reviewDocuments = computed<ExecutionReviewDocItem[]>(() => {
  const exec = execution.value
  if (!exec) return []
  const pending = exec.pending
  const unsignedId = pending?.draft_document_id || exec.draft_document_id || null
  const submittedId = pending?.review_document_id || pending?.document_id || null
  const hasDistinctSubmitted = Boolean(submittedId && submittedId !== unsignedId)

  const items: ExecutionReviewDocItem[] = []
  const seen = new Set<string>()
  const submittedMeta = [
    formatBytes(pending?.document_size),
    pending?.submitted_by_name ? `Submitted by ${pending.submitted_by_name}` : 'Submitted for confirmation',
  ].filter(Boolean).join(' · ')

  if (submittedId && hasDistinctSubmitted) {
    const isNotarized = pending?.document_category === 'notarized' || pending?.stage === 'Signed'
    const badge = isNotarized ? 'Notarized Version' : 'Signed Version'
    items.push({
      id: submittedId,
      name: pending?.document_name || `${badge}.pdf`,
      badge,
      badgeClass: isNotarized
        ? 'bg-emerald-50 text-emerald-700 border-emerald-200'
        : 'bg-blue-50 text-brand-navy border-blue-200',
      subtext: submittedMeta,
    })
    seen.add(submittedId)

    if (isNotarized) {
      const signedEvent = exec.history.find(
        e => e.stage === 'For Signing' && e.state === 'confirmed' && e.document_id && !seen.has(e.document_id),
      )
      if (signedEvent?.document_id) {
        items.push({
          id: signedEvent.document_id,
          name: signedEvent.document_name || 'Signed Contract.pdf',
          badge: 'Signed Version',
          badgeClass: 'bg-blue-50 text-brand-navy border-blue-200',
          subtext: 'Confirmed signed contract',
        })
        seen.add(signedEvent.document_id)
      }
    }
  }

  if (unsignedId && !seen.has(unsignedId)) {
    items.push({
      id: unsignedId,
      name: hasDistinctSubmitted ? 'Unsigned Contract Draft' : (pending?.document_name || 'Unsigned Contract Draft'),
      badge: 'Unsigned Version',
      badgeClass: 'bg-slate-100 text-slate-700 border-slate-200',
      subtext: hasDistinctSubmitted ? 'Approved draft before signing' : submittedMeta,
    })
    seen.add(unsignedId)
  }

  return items
})

const activeDocument = computed(() => reviewDocuments.value.find(d => d.id === activeDocId.value) ?? reviewDocuments.value[0] ?? null)
const stageLabel = computed(() => {
  const stage = execution.value?.pending?.stage ?? execution.value?.stage
  return stage === 'Signed' ? 'Notarized PDF' : 'Signed PDF'
})
const nextStage = computed(() => nextExecutionStage(execution.value?.pending?.stage ?? execution.value?.stage))

const confirmDialogDescription = computed(() => {
  const current = execution.value?.pending?.stage ?? execution.value?.stage ?? 'current stage'
  const target = nextStage.value ?? 'the next stage'
  return `Are you sure you want to confirm this ${stageLabel.value} submission? This will advance the contract from ${current} to ${target}.`
})

const hasPendingDocumentReview = computed(() => {
  const exec = execution.value
  if (!exec?.pending) return false
  return stageRequiresDocument(exec.pending.stage ?? exec.stage) && reviewDocuments.value.length > 0
})

async function loadDocumentBlob(docId: string) {
  if (!docId) return
  loadingPdf.value = true
  pdfLoadError.value = ''
  if (pdfUrl.value) {
    URL.revokeObjectURL(pdfUrl.value)
    pdfUrl.value = ''
  }
  try {
    const bytes = await loadDraft(docId)
    pdfUrl.value = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' }))
  } catch (err) {
    pdfLoadError.value = err instanceof Error ? err.message : 'Failed to load document PDF.'
  } finally {
    loadingPdf.value = false
  }
}

function handleSelectDoc(docId: string) {
  if (activeDocId.value === docId && pdfUrl.value) return
  activeDocId.value = docId
  void loadDocumentBlob(docId)
}

async function initPage() {
  await Promise.all([fetchContracts(), load()])
  const firstDoc = reviewDocuments.value[0]
  if (firstDoc) {
    activeDocId.value = firstDoc.id
    await loadDocumentBlob(firstDoc.id)
  }
  if (route.query.intent === 'return' && execution.value?.allowed.confirm) {
    showReturnDialog.value = true
  }
}

async function submitDecision(action: 'confirm' | 'return', reason?: string) {
  const exec = execution.value
  if (submitting.value || !exec?.stage || !exec.pending) return

  submitting.value = true
  try {
    const body = new FormData()
    body.set('action', action)
    body.set('operation_id', operationId.value)
    body.set('stage', exec.stage)
    if (exec.draft_document_id) {
      body.set('draft_document_id', exec.draft_document_id)
    }
    body.set('submission_id', String(exec.pending.id))
    if (reason) body.set('reason', reason)

    await submit(body)
    showConfirmDialog.value = false
    showReturnDialog.value = false
    invalidateContracts()
    invalidateRequests()
    success(
      action === 'confirm' ? 'Submission Confirmed' : 'Submission Returned',
      action === 'confirm'
        ? `Contract advanced to ${nextStage.value ?? 'the next stage'}.`
        : 'Submission returned to the contract owner for revision.',
    )
    router.push(backUrl.value)
  } catch (err) {
    const msg = err instanceof Error ? err.message : 'Could not complete execution decision.'
    toastError('Decision failed', msg)
    if (err instanceof ExecutionSubmitError && err.status === 409) {
      operationId.value = crypto.randomUUID()
      showConfirmDialog.value = false
      showReturnDialog.value = false
      await initPage()
    }
  } finally {
    submitting.value = false
  }
}

watch(reviewDocuments, (docs) => {
  if (!activeDocId.value && docs[0]) {
    activeDocId.value = docs[0].id
    void loadDocumentBlob(docs[0].id)
  }
})

onMounted(initPage)
onUnmounted(() => {
  if (pdfUrl.value) URL.revokeObjectURL(pdfUrl.value)
})
</script>

<template>
  <div class="mx-auto flex max-w-7xl flex-col gap-4 p-4 sm:px-8 lg:min-h-[calc(100dvh-4rem)] font-poppins">
    <!-- Loading State -->
    <div v-if="loadingExecution" class="space-y-4 animate-pulse">
      <div class="h-24 rounded-2xl border border-slate-200 bg-white" />
      <div class="h-[65dvh] rounded-2xl border border-slate-200 bg-white" />
    </div>

    <!-- Error State -->
    <div v-else-if="executionError" class="rounded-2xl border border-red-200 bg-red-50 p-8 text-center space-y-3">
      <AlertCircle class="size-8 text-red-500 mx-auto" />
      <h2 class="text-base font-bold text-red-800">Could Not Load Execution Submission</h2>
      <p class="text-xs font-montserrat text-red-700">{{ executionError }}</p>
      <div class="flex items-center justify-center gap-2 pt-2">
        <Button type="button" variant="outline" size="sm" @click="initPage">Try Again</Button>
        <Button type="button" variant="outline" size="sm" @click="router.push(backUrl)">
          <ArrowLeft class="size-4" /> Back to Contract
        </Button>
      </div>
    </div>

    <!-- No Pending Document Submission -->
    <div v-else-if="!hasPendingDocumentReview" class="rounded-2xl border border-slate-200 bg-white p-8 text-center space-y-3">
      <AlertCircle class="size-8 text-slate-400 mx-auto" />
      <h2 class="text-base font-bold text-slate-800">No Pending Document Submission</h2>
      <p class="text-xs font-montserrat text-slate-500 max-w-md mx-auto">
        This submission may have already been confirmed, returned, or does not require document review.
      </p>
      <Button type="button" variant="outline" size="sm" @click="router.push(backUrl)">
        <ArrowLeft class="size-4" /> Back to Contract
      </Button>
    </div>

    <!-- Full-Page Document Review Workspace -->
    <template v-else-if="execution">
      <ExecutionReviewHeader
        :contract-title="contract?.businessPartner ?? `Contract #${contractId}`"
        :contract-code="contract?.contractCode ?? contractId"
        :stage="execution.pending?.stage ?? execution.stage"
        :submitted-by="execution.pending?.submitted_by_name"
        :submitted-at="execution.pending?.created_at"
        :documents="reviewDocuments"
        :active-doc-id="activeDocId"
        :can-confirm="Boolean(execution.allowed.confirm)"
        :submitting="submitting"
        @back="router.push(backUrl)"
        @select-doc="handleSelectDoc"
        @confirm="showConfirmDialog = true"
        @return="showReturnDialog = true"
      />

      <ExecutionReviewViewer
        :pdf-url="pdfUrl"
        :file-name="activeDocument?.name ?? 'document.pdf'"
        :loading="loadingPdf"
        :load-error="pdfLoadError"
        @retry="activeDocId && loadDocumentBlob(activeDocId)"
      />
    </template>

    <!-- Second-step "Are you sure?" modal for Confirm Submission -->
    <ConfirmationDialog
      v-model:open="showConfirmDialog"
      title="Are you sure?"
      :description="confirmDialogDescription"
      confirm-label="Yes, Confirm Submission"
      variant="default"
      :loading="submitting"
      @confirm="submitDecision('confirm')"
    />

    <!-- Return Submission reason + "Are you sure?" dialog -->
    <ReturnSubmissionDialog
      v-model:open="showReturnDialog"
      :stage-label="stageLabel"
      :loading="submitting"
      @confirm="reason => submitDecision('return', reason)"
    />
  </div>
</template>
