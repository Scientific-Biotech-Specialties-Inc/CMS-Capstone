<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted, shallowRef } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ArrowLeft, FileSignature, AlertCircle, ShieldAlert } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { useToast } from '@/composables/useToast'
import { useAuth } from '@/composables/useAuth'
import { useApiCache } from '@/composables/useApiCache'
import { useAntiScreenshot } from '@/composables/useAntiScreenshot'
import { ExecutionSubmitError, useContractExecution } from '@/composables/useContractExecution'
import { signDraftPdf, type SignaturePlacement } from '../ContractDetail/signDraftPdf'
import SignerDetailsPanel from './SignerDetailsPanel.vue'
import PdfSignatureWorkspace from './PdfSignatureWorkspace.vue'
import AntiScreenshotOverlay from './AntiScreenshotOverlay.vue'

const route = useRoute()
const router = useRouter()
const { success, warning, error: toastError } = useToast()
const { state: authState, fullName, role: authRole } = useAuth()
const { state: cacheState, fetchContracts, invalidateContracts, invalidateRequests } = useApiCache()

const {
  isShieldActive,
  shieldReason,
  watermarkTimestamp,
  dismissShield,
  handleContextMenu,
  handleDragStart,
} = useAntiScreenshot({
  onBlockedAttempt: (reason) => {
    if (reason === 'contextmenu') {
      warning('Action Restricted', 'Right-click is disabled during the e-signature process.')
    } else {
      warning('Screenshots Disabled', 'Screen capture and printing are restricted during the e-signature process.')
    }
  },
})

const contractId = route.params.id as string
const portal = computed(() => {
  if (route.path.startsWith('/admin')) return 'admin'
  if (route.path.startsWith('/manager')) return 'manager'
  return 'sales'
})
const backUrl = computed(() => `/${portal.value}/contracts/${contractId}`)

const { state: executionState, load: loadExecution, submit, loadDraft } = useContractExecution(contractId)

const draftBytes = shallowRef<ArrayBuffer | null>(null)
const previewUrl = ref('')
const uploadedFile = ref<File | null>(null)
const uploadedPreviewUrl = ref('')
const loadingPdf = ref(true)
const draftLoadError = ref('')
const contract = computed(() => cacheState.contracts?.find(c => String(c.id) === String(contractId)))

const LEGAL_CONSENT_TEXT = 'I confirm my intent to sign this approved draft at the position shown. Legally binding under RA 8792 (Philippine E-Commerce Act).'

const signerName = computed(() => fullName.value)
const signerEmail = computed(() => authState.user?.email ?? '')
const signerRole = computed(() => authRole.value ?? '')
const signingMethod = ref<'e_signature' | 'scanned_upload'>(route.query.method === 'upload' ? 'scanned_upload' : 'e_signature')
const signature = ref<string | null>(null)
const signatureWidth = ref(0.20)
const includeNameBelowSignature = ref(false)
const placement = ref<SignaturePlacement | null>(null)
const consent = ref(false)
const submitting = ref(false)
const attemptedSubmit = ref(false)
const submitError = ref('')
const operationId = ref(crypto.randomUUID())

const activePreviewUrl = computed(() =>
  signingMethod.value === 'scanned_upload'
    ? (uploadedPreviewUrl.value || previewUrl.value)
    : previewUrl.value,
)

function handleUploadedFile(file: File | null) {
  submitError.value = ''
  if (uploadedPreviewUrl.value) {
    URL.revokeObjectURL(uploadedPreviewUrl.value)
    uploadedPreviewUrl.value = ''
  }
  if (!file) {
    uploadedFile.value = null
    return
  }
  if (!file.name.toLowerCase().endsWith('.pdf') || file.size > 10 * 1024 * 1024) {
    uploadedFile.value = null
    submitError.value = 'Select a PDF of 10 MB or less.'
    return
  }
  uploadedFile.value = file
  uploadedPreviewUrl.value = URL.createObjectURL(file)
}

async function initDraft() {
  loadingPdf.value = true
  draftLoadError.value = ''
  if (previewUrl.value) {
    URL.revokeObjectURL(previewUrl.value)
    previewUrl.value = ''
  }
  await Promise.all([fetchContracts(), loadExecution()])
  const draftId = executionState.value?.draft_document_id
  if (!draftId) {
    signingMethod.value = 'scanned_upload'
    loadingPdf.value = false
    return
  }
  try {
    const bytes = await loadDraft(draftId)
    draftBytes.value = bytes
    previewUrl.value = URL.createObjectURL(new Blob([bytes], { type: 'application/pdf' }))
  } catch (err) {
    const msg = err instanceof Error ? err.message : 'Failed to load the approved draft PDF.'
    draftLoadError.value = msg
    toastError('Draft PDF unavailable', msg)
  } finally {
    loadingPdf.value = false
  }
}

onMounted(initDraft)
onUnmounted(() => {
  if (previewUrl.value) URL.revokeObjectURL(previewUrl.value)
  if (uploadedPreviewUrl.value) URL.revokeObjectURL(uploadedPreviewUrl.value)
})

async function handleSubmit() {
  submitError.value = ''
  attemptedSubmit.value = true

  if (signingMethod.value === 'scanned_upload') {
    if (!uploadedFile.value) {
      submitError.value = 'Please attach a signed PDF document to continue.'
      return
    }
    submitting.value = true
    try {
      const body = new FormData()
      body.set('action', 'submit')
      body.set('operation_id', operationId.value)
      body.set('stage', 'For Signing')
      if (executionState.value?.draft_document_id) {
        body.set('draft_document_id', executionState.value.draft_document_id)
      }
      body.set('method', 'scanned_upload')
      body.set('file', uploadedFile.value)

      await submit(body)
      invalidateContracts()
      invalidateRequests()
      success('Signed PDF submitted for review')
      router.push(backUrl.value)
    } catch (err) {
      const msg = err instanceof Error ? err.message : 'Failed to submit signed PDF.'
      submitError.value = msg
      toastError('Signed PDF submission failed', msg)
      if (err instanceof ExecutionSubmitError && err.status === 409) {
        operationId.value = crypto.randomUUID()
        void loadExecution()
      }
    } finally {
      submitting.value = false
    }
    return
  }

  if (!signerName.value.trim() || !signature.value || !placement.value || !consent.value) {
    submitError.value = 'Please complete all required fields (*) and place your signature on the PDF.'
    return
  }
  if (!draftBytes.value) {
    submitError.value = 'The draft PDF is not loaded. Please try again.'
    return
  }

  submitting.value = true
  try {
    const signedFile = await signDraftPdf(draftBytes.value, signature.value, placement.value, {
      contractCode: contract.value?.contractCode ?? contractId,
      contractTitle: contract.value?.businessPartner,
      signerName: signerName.value.trim(),
      signerEmail: signerEmail.value || undefined,
      signerRole: signerRole.value || undefined,
      consentText: LEGAL_CONSENT_TEXT,
      includeNameBelowSignature: includeNameBelowSignature.value,
    })
    const body = new FormData()
    body.set('action', 'submit')
    body.set('operation_id', operationId.value)
    body.set('stage', 'For Signing')
    if (executionState.value?.draft_document_id) {
      body.set('draft_document_id', executionState.value.draft_document_id)
    }
    body.set('method', 'e_signature')
    body.set('signer_name', signerName.value.trim())
    body.set('signature_page', String(placement.value.page))
    body.set('signature_x', String(placement.value.x))
    body.set('signature_y', String(placement.value.y))
    body.set('signature_width', String(signatureWidth.value))
    body.set('consent_accepted', '1')
    body.set('consent_text', LEGAL_CONSENT_TEXT)
    body.set('file', signedFile)

    await submit(body)
    invalidateContracts()
    invalidateRequests()
    success('Contract signed successfully and submitted for review')
    router.push(backUrl.value)
  } catch (err) {
    const msg = err instanceof Error ? err.message : 'Failed to save signed contract.'
    submitError.value = msg
    toastError('Signed PDF submission failed', msg)
    if (err instanceof ExecutionSubmitError && err.status === 409) {
      operationId.value = crypto.randomUUID()
      void loadExecution()
    }
  } finally {
    submitting.value = false
  }
}
</script>

<template>
  <AntiScreenshotOverlay
    :is-shield-active="isShieldActive"
    :shield-reason="shieldReason"
    :signer-name="signerName"
    :signer-email="signerEmail"
    :contract-code="contract?.contractCode ?? contractId"
    :timestamp="watermarkTimestamp"
    @resume="dismissShield"
  />

  <div
    class="anti-screenshot-protected mx-auto flex max-w-7xl flex-col gap-4 p-4 font-poppins select-none sm:px-8 lg:h-full transition-[filter] duration-150"
    :class="{ 'blur-xl pointer-events-none': isShieldActive }"
    @contextmenu="handleContextMenu"
    @dragstart="handleDragStart"
  >
    <div class="flex shrink-0 flex-col justify-between gap-4 border-b border-black/5 pb-4 sm:flex-row sm:items-center">
      <div class="min-w-0 space-y-1">
        <div class="flex items-center gap-2">
          <span class="shrink-0 rounded-lg bg-brand-navy/10 p-2 text-brand-navy"><FileSignature class="size-4" /></span>
          <h1 class="min-w-0 break-words text-xl font-bold text-slate-800 sm:text-2xl">
            Sign Contract: {{ contract?.businessPartner ?? `Contract #${contractId}` }}
          </h1>
        </div>
        <div class="inline-flex items-center gap-1.5 rounded-full border border-amber-300 bg-[#FFFBEB] px-3 py-0.5 text-[11px] font-semibold text-amber-700">
          <ShieldAlert class="size-3.5 shrink-0" />
          Protected Signing Session · Screenshots &amp; Printing Disabled
        </div>
      </div>
      <Button variant="outline" size="sm" class="shrink-0 self-start sm:self-auto" :disabled="submitting" @click="router.push(backUrl)">
        <ArrowLeft class="size-4" />
        Back to Contract
      </Button>
    </div>

    <!-- Missing draft or draft load error (only blocks e-signature mode; upload mode stays available) -->
    <div v-if="!loadingPdf && !draftBytes && signingMethod === 'e_signature'" class="rounded-2xl border border-red-200 bg-red-50 p-6 text-center space-y-3">
      <AlertCircle class="size-8 text-red-500 mx-auto" />
      <h2 class="text-base font-bold text-red-800">
        {{ draftLoadError ? 'Could Not Open Approved Draft PDF' : 'No Approved Draft PDF Found' }}
      </h2>
      <p class="text-xs text-red-600 max-w-md mx-auto">
        {{ draftLoadError || 'In-app e-signing requires an approved draft PDF document. You can switch to "Upload Signed PDF" instead.' }}
      </p>
      <div class="flex flex-wrap items-center justify-center gap-2 pt-2">
        <Button v-if="draftLoadError" variant="outline" size="sm" @click="initDraft">
          Try Again
        </Button>
        <Button size="sm" class="bg-brand-navy text-white hover:bg-brand-dark" @click="signingMethod = 'scanned_upload'">
          Switch to Upload Signed PDF
        </Button>
        <Button variant="outline" size="sm" @click="router.push(backUrl)">
          Return to Contract
        </Button>
      </div>
    </div>

    <!-- Main Workspace Layout -->
    <div v-else class="grid grid-cols-1 gap-4 lg:min-h-0 lg:flex-1 lg:grid-cols-12 lg:grid-rows-1">
      <SignerDetailsPanel
        class="min-w-0 lg:col-span-5"
        :signer-name="signerName"
        :signer-email="signerEmail"
        :signer-role="signerRole"
        :signature="signature"
        :signature-width="signatureWidth"
        :include-name-below-signature="includeNameBelowSignature"
        :signing-method="signingMethod"
        :uploaded-file="uploadedFile"
        :can-e-sign="Boolean(draftBytes)"
        :consent="consent"
        :has-placement="!!placement"
        :submitting="submitting"
        :disabled="loadingPdf && signingMethod === 'e_signature'"
        :attempted-submit="attemptedSubmit"
        :error="submitError"
        @update:signature="signature = $event"
        @update:signature-width="signatureWidth = $event"
        @update:include-name-below-signature="includeNameBelowSignature = $event"
        @update:signing-method="signingMethod = $event; submitError = ''; attemptedSubmit = false"
        @update:uploaded-file="handleUploadedFile"
        @update:consent="consent = $event"
        @submit="handleSubmit"
      />

      <!-- Right Column: PDF Workspace & Interactive Placement (7 cols) -->
      <PdfSignatureWorkspace
        v-if="activePreviewUrl"
        class="min-w-0 lg:col-span-7"
        :pdf-source="activePreviewUrl"
        :signature="signature"
        :signature-width="signatureWidth"
        :signer-name="signerName"
        :include-name-below-signature="includeNameBelowSignature"
        :readonly-preview="signingMethod === 'scanned_upload'"
        :placement="placement"
        :disabled="submitting"
        :attempted-submit="attemptedSubmit"
        @update:placement="placement = $event"
        @update:signature-width="signatureWidth = $event"
      />
      <div
        v-else-if="signingMethod === 'scanned_upload'"
        class="lg:col-span-7 flex flex-col items-center justify-center rounded-2xl border border-dashed border-slate-300 bg-white p-10 text-center text-slate-400"
      >
        <p class="text-sm font-semibold text-slate-600">Select a signed PDF on the left to preview it full-size here.</p>
        <p class="mt-1 text-xs font-montserrat text-slate-400">Once verified, click Submit Signed PDF to send it for confirmation.</p>
      </div>
    </div>
  </div>
</template>

