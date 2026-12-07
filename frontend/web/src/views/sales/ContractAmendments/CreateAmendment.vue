<script setup lang="ts">
import { reactive, computed, ref, onMounted, watch } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { ArrowLeft, Loader2, Lock, RefreshCw } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { useToast } from '@/composables/useToast'
import { useAuth } from '@/composables/useAuth'
import { useApiCache } from '@/composables/useApiCache'
import { useAmendmentStore } from '@/composables/useAmendmentStore'
import { useAmendmentDraft } from '@/composables/useAmendmentDraft'
import DocumentUpload from '../Contracts/DocumentUpload.vue'
import ExistingContractDocs from './ExistingContractDocs.vue'
import { isContractSignedLocked, type ContractRegion, type UploadedDoc } from '@/types/contract'
import ConfirmationDialog from '@/components/shared/ConfirmationDialog.vue'

const router = useRouter()
const route = useRoute()
const { success, error } = useToast()
const { state: authState } = useAuth()
const { state: cacheState, fetchContracts } = useApiCache()
const amendmentStore = useAmendmentStore()
const { saveAmendmentDraft, restoreAmendmentDraft, clearAmendmentDraft } = useAmendmentDraft()

const id = route.params.id as string
const draftStorageKey = `cms_amend_draft_${id}`

function saveDraftSession() {
  try {
    const serializableDocs = newDocs.value
      .filter(d => d.uploadStatus !== 'error')
      .map(({ file: _file, previewUrl: _url, ...rest }) => rest)
    sessionStorage.setItem(draftStorageKey, JSON.stringify({
      form: { ...form },
      docs: serializableDocs,
    }))
  } catch { /* ignore quota errors */ }
}

function clearDraftSession() {
  try {
    sessionStorage.removeItem(draftStorageKey)
  } catch { /* ignore */ }
}

function restoreDraftSession(): boolean {
  try {
    const raw = sessionStorage.getItem(draftStorageKey)
    if (!raw) return false
    const parsed = JSON.parse(raw)
    if (parsed?.form) Object.assign(form, parsed.form)
    if (Array.isArray(parsed?.docs)) newDocs.value = parsed.docs
    return true
  } catch {
    return false
  }
}

// Derive role prefix from current URL path
const rolePrefix = computed(() => {
  if (route.path.startsWith('/admin')) return '/admin'
  if (route.path.startsWith('/manager')) return '/manager'
  return '/sales'
})

const loading = ref(false)
const showConfirm = ref(false)
const existingDocs = ref<UploadedDoc[]>([])
const newDocs = ref<UploadedDoc[]>([])
const contract = ref<any | null>(null)
const loadingContract = ref(true)

const toDateInput = (val?: string | null) => (val ? String(val).slice(0, 10) : '')

const isContractSigned = computed(() => {
  if (!contract.value) return false
  return isContractSignedLocked({
    ...contract.value,
    docs: existingDocs.value.length > 0 ? existingDocs.value : contract.value.docs,
  })
})

const originalStartDate = computed(() => toDateInput(contract.value?.startDate))
const originalEndDate = computed(() => toDateInput(contract.value?.endDate))

interface FormState {
  businessPartner: string
  category:        string
  itemCode:        string
  description:     string
  serialNo:        string
  sbuNumber:       string
  region:          ContractRegion | ''
  startDate:       string
  endDate:         string
  reason:          string
}

const form = reactive<FormState>({
  businessPartner: '',
  category:        '',
  itemCode:        '',
  description:     '',
  serialNo:        '',
  sbuNumber:       '',
  region:          '',
  startDate:       '',
  endDate:         '',
  reason:          '',
})

const touched = reactive<Record<keyof FormState, boolean>>({
  businessPartner: false,
  category:        false,
  itemCode:        false,
  description:     false,
  serialNo:        false,
  sbuNumber:       false,
  region:          false,
  startDate:       false,
  endDate:         false,
  reason:          false,
})

const errors = computed(() => ({
  businessPartner: touched.businessPartner && !form.businessPartner.trim() ? 'Business partner is required.' : '',
  category:        touched.category        && !form.category               ? 'Category is required.' : '',
  itemCode:        touched.itemCode        && !form.itemCode.trim()
    ? 'Item code is required.'
    : touched.itemCode && !/^ITM-\d{4}$/.test(form.itemCode.trim())
    ? 'Item code must start with ITM- followed by 4 digits (e.g., ITM-0041).'
    : '',
  description:     touched.description     && !form.description.trim()     ? 'Description is required.' : '',
  serialNo:        touched.serialNo        && !form.serialNo.trim()
    ? 'Serial number is required.'
    : touched.serialNo && !/^SN-\d{4}-\d{4}$/.test(form.serialNo.trim())
    ? 'Serial number must be in the format SN-YYYY-xxxx (e.g., SN-2024-0041).'
    : '',
  sbuNumber:       touched.sbuNumber       && !form.sbuNumber.trim()
    ? 'SBU number is required.'
    : touched.sbuNumber && !/^SBU-\d{3}$/.test(form.sbuNumber.trim())
    ? 'SBU number must start with SBU- followed by 3 digits (e.g., SBU-001).'
    : '',
  region:          touched.region          && !form.region                 ? 'Region is required.' : '',
  startDate:       touched.startDate       && !form.startDate              ? 'Start date is required.' : '',
  endDate:         touched.endDate         && !form.endDate
    ? 'End date is required.'
    : touched.endDate && form.startDate && form.endDate <= form.startDate
    ? 'End date must be after start date.'
    : '',
  reason:          touched.reason          && !form.reason.trim()          ? 'Reason for amendment is required.' : '',
}))

const categories = [
  'Service Agreement',
  'Partnership Agreement',
  'Supply Contract',
  'Equipment Lease',
  'Equipment Maintenance',
]

const regions: ContractRegion[] = ['Luzon', 'Visayas', 'Mindanao']

function touchAll() {
  (Object.keys(touched) as (keyof FormState)[]).forEach(k => { touched[k] = true })
}

function isValid() {
  return (
    form.businessPartner.trim() &&
    form.category &&
    form.itemCode.trim() && /^ITM-\d{4}$/.test(form.itemCode.trim()) &&
    form.description.trim() &&
    form.serialNo.trim() && /^SN-\d{4}-\d{4}$/.test(form.serialNo.trim()) &&
    form.sbuNumber.trim() && /^SBU-\d{3}$/.test(form.sbuNumber.trim()) &&
    form.region &&
    form.startDate &&
    form.endDate && form.endDate > form.startDate &&
    form.reason.trim()
  )
}

const isUploadingOrScanFailed = computed(() => {
  return newDocs.value.some(d => d.uploadStatus === 'uploading' || d.uploadStatus === 'scanning' || d.uploadStatus === 'error')
})

function handleSubmit() {
  if (isContractSigned.value) {
    error('Amendments Locked', 'Amendments are locked because this contract is already signed.')
    return
  }
  touchAll()
  if (!isValid()) return
  showConfirm.value = true
}

async function confirmSubmit() {
  if (isContractSigned.value) {
    showConfirm.value = false
    error('Amendments Locked', 'Amendments are locked because this contract is already signed.')
    return
  }
  loading.value = true
  showConfirm.value = false
  try {
    const payload = {
      businessPartner: form.businessPartner,
      category:        form.category,
      itemCode:        form.itemCode,
      description:     form.description,
      serialNo:        form.serialNo,
      sbuNumber:       form.sbuNumber,
      region:          form.region as ContractRegion,
      startDate:       isContractSigned.value ? originalStartDate.value : form.startDate,
      endDate:         isContractSigned.value ? originalEndDate.value : form.endDate,
      docs:            [...newDocs.value],
    }

    await amendmentStore.createAmendment(contract.value, payload, form.reason)
    clearAmendmentDraft()
    clearDraftSession()

    success('Amendment Submitted', 'Contract amendment request has been sent for review.')
    // Redirect back to the contract detail page
    router.push(`${rolePrefix.value}/contracts/${id}`)
  } catch (err) {
    const msg = err instanceof Error && err.message ? err.message : 'Could not create amendment request.'
    error('Submission failed', msg)
  } finally {
    loading.value = false
  }
}

function handleCancel() {
  clearAmendmentDraft()
  clearDraftSession()
  router.push(`${rolePrefix.value}/contracts/${id}`)
}

function handlePreviewDoc(doc: UploadedDoc) {
  if (!doc.id) return
  saveAmendmentDraft(id, { ...form }, newDocs.value)
  saveDraftSession()
  const role = route.path.startsWith('/admin') ? 'admin' : route.path.startsWith('/manager') ? 'manager' : 'sales'
  router.push(`/${role}/contracts/${id}/documents/${doc.id}?from=amend&docName=${encodeURIComponent(doc.name)}&docSize=${doc.size}&docType=${doc.type}&role=${role}`)
}

function replacedDocName(doc: UploadedDoc): string {
  if (doc.replacesDocumentName) return doc.replacesDocumentName
  if (!doc.replacesDocumentId) return ''
  return existingDocs.value.find(d => d.id === doc.replacesDocumentId)?.name || 'previous document'
}

watch([() => ({ ...form }), newDocs], () => {
  if (contract.value) saveDraftSession()
}, { deep: true })

onMounted(async () => {
  loadingContract.value = true
  let c: any = null
  try {
    // Always fetch fresh contract state so signed status and documents are never stale
    const isPrivileged = route.path.startsWith('/manager') || route.path.startsWith('/admin')
    const userId = isPrivileged ? undefined : authState.user?.id
    await fetchContracts(userId, true)
    c = (cacheState.contracts || []).find(item => item.id === id)
  } catch (e) {
    console.error(e)
    c = (cacheState.contracts || []).find(item => item.id === id)
  } finally {
    loadingContract.value = false
  }

  if (c) {
    if (c.approvalStatus !== 'Approved') {
      clearDraftSession()
      error('Error', 'Cannot create amendment for an unapproved contract.')
      router.push(`${rolePrefix.value}/contracts/${id}`)
      return
    }
    contract.value = c
    existingDocs.value = [...(c.docs || [])]

    const restored = restoreAmendmentDraft(id)
    if (restored) {
      Object.assign(form, {
        ...restored.form,
        startDate: toDateInput(restored.form.startDate),
        endDate:   toDateInput(restored.form.endDate),
      })
      newDocs.value = [...restored.newDocs]
    } else if (restoreDraftSession()) {
      form.startDate = toDateInput(form.startDate)
      form.endDate   = toDateInput(form.endDate)
    } else {
      Object.assign(form, {
        businessPartner: c.businessPartner,
        category:        c.category,
        itemCode:        c.itemCode,
        description:     c.description,
        serialNo:        c.serialNo,
        sbuNumber:       c.sbuNumber || '',
        region:          c.region,
        startDate:       toDateInput(c.startDate),
        endDate:         toDateInput(c.endDate),
        reason:          '',
      })
      newDocs.value = []
    }

    // Re-pin dates to original contract values when signed so stale drafts cannot bypass the lock
    if (isContractSigned.value) {
      form.startDate = originalStartDate.value
      form.endDate = originalEndDate.value
    }
  } else {
    error('Error', 'Contract details could not be loaded.')
    router.push(`${rolePrefix.value}/contracts`)
  }
})
</script>

<template>
  <div class="p-8 space-y-6">
    <!-- Header -->
    <div class="flex items-center gap-4">
      <button @click="handleCancel"
        class="flex items-center justify-center w-9 h-9 rounded-lg border border-black/10 bg-white hover:bg-black/4 text-black/50 hover:text-black transition shrink-0">
        <ArrowLeft class="w-4 h-4" />
      </button>
      <div class="flex-1">
        <h1 class="text-xl font-semibold text-black">Create Amendment</h1>
        <p class="text-sm text-black/40 mt-0.5">Propose changes to contract and submit for approval.</p>
      </div>
    </div>

    <!-- Loading -->
    <div v-if="loadingContract" class="flex flex-col items-center justify-center py-20 gap-2">
      <Loader2 class="w-8 h-8 animate-spin text-brand-navy" />
      <span class="text-sm text-black/40 font-medium">Loading contract details...</span>
    </div>

    <!-- Form card -->
    <div v-else-if="contract" class="bg-white rounded-lg border border-black/8 shadow-sm overflow-hidden font-poppins">

      <!-- Signed Contract Full Lock Banner -->
      <div
        v-if="isContractSigned"
        role="status"
        class="px-6 py-4 border-b border-amber-200 bg-amber-50 flex flex-wrap items-center justify-between gap-4"
      >
        <div class="flex items-start gap-3">
          <span class="inline-flex size-9 shrink-0 items-center justify-center rounded-lg bg-amber-100 text-amber-800 border border-amber-200">
            <Lock class="w-4 h-4" />
          </span>
          <div>
            <p class="text-sm font-semibold text-amber-950">Amendments Locked — Contract Already Signed</p>
            <p class="text-xs text-amber-900/80 font-montserrat mt-0.5">
              This contract has already been signed and is legally immutable. All fields and documents are locked against amendment.
            </p>
          </div>
        </div>
        <Button variant="outline" size="sm" @click="handleCancel" class="border-amber-300 bg-white text-amber-950 hover:bg-amber-100/60 shrink-0">
          Back to Contract
        </Button>
      </div>

      <fieldset :disabled="isContractSigned" :class="isContractSigned ? 'opacity-65 pointer-events-none select-none' : ''">
      <!-- Section: Amendment Reason -->
      <div class="px-6 py-5 border-b border-black/6 bg-brand-blue/5">
        <h2 class="text-xs font-bold text-brand-navy uppercase tracking-widest mb-3">Amendment Reason</h2>
        <div class="flex flex-col gap-1.5">
          <label class="text-xs font-semibold text-black/55">Why are you amending this contract? <span class="text-red-500">*</span></label>
          <textarea
            v-model="form.reason"
            @blur="touched.reason = true"
            rows="3"
            placeholder="Provide a detailed reason for this amendment (e.g. Extending end date by 1 year to cover phase 2 support)..."
            class="w-full rounded-lg border px-3 py-2 text-sm placeholder:text-black/25 focus:outline-none focus:ring-2 transition"
            :class="errors.reason
              ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
              : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15'"
          />
          <p v-if="errors.reason" class="text-xs text-red-500 font-medium">{{ errors.reason }}</p>
        </div>
      </div>

      <!-- Section: Contract Info -->
      <div class="px-6 py-5 border-b border-black/6">
        <h2 class="text-xs font-semibold text-black/40 uppercase tracking-widest mb-4">Contract Details</h2>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
          <!-- Business Partner -->
          <div class="flex flex-col gap-1.5">
            <label class="text-xs font-semibold text-black/55">Business Partner <span class="text-red-500">*</span></label>
            <input
              v-model="form.businessPartner"
              @blur="touched.businessPartner = true"
              type="text"
              class="h-9 rounded-lg border px-3 text-sm focus:outline-none focus:ring-2 transition w-full"
              :class="errors.businessPartner
                ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
                : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15'"
            />
            <p v-if="errors.businessPartner" class="text-xs text-red-500">{{ errors.businessPartner }}</p>
          </div>

          <!-- Category -->
          <div class="flex flex-col gap-1.5">
            <label class="text-xs font-semibold text-black/55">Category <span class="text-red-500">*</span></label>
            <select
              v-model="form.category"
              @blur="touched.category = true"
              class="h-9 rounded-lg border px-3 text-sm bg-white focus:outline-none focus:ring-2 transition"
              :class="[
                !form.category ? 'text-black/30' : 'text-black',
                errors.category
                  ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
                  : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15'
              ]">
              <option value="" disabled>Select category</option>
              <option v-for="c in categories" :key="c" :value="c">{{ c }}</option>
            </select>
            <p v-if="errors.category" class="text-xs text-red-500">{{ errors.category }}</p>
          </div>

          <!-- SBU Number -->
          <div class="flex flex-col gap-1.5">
            <label class="text-xs font-semibold text-black/55">SBU Number <span class="text-red-500">*</span></label>
            <input
              v-model="form.sbuNumber"
              @blur="touched.sbuNumber = true"
              type="text"
              placeholder="e.g. SBU-001"
              class="h-9 rounded-lg border px-3 text-sm font-mono focus:outline-none focus:ring-2 transition"
              :class="errors.sbuNumber
                ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
                : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15'"
            />
            <p v-if="errors.sbuNumber" class="text-xs text-red-500">{{ errors.sbuNumber }}</p>
          </div>
        </div>
      </div>

      <!-- Section: Item Details -->
      <div class="px-6 py-5 border-b border-black/6">
        <h2 class="text-xs font-semibold text-black/40 uppercase tracking-widest mb-4">Item Details</h2>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
          <!-- Item Code -->
          <div class="flex flex-col gap-1.5">
            <label class="text-xs font-semibold text-black/55">Item Code <span class="text-red-500">*</span></label>
            <input
              v-model="form.itemCode"
              @blur="touched.itemCode = true"
              type="text"
              placeholder="e.g. ITM-0041"
              class="h-9 rounded-lg border px-3 text-sm font-mono focus:outline-none focus:ring-2 transition"
              :class="errors.itemCode
                ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
                : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15'"
            />
            <p v-if="errors.itemCode" class="text-xs text-red-500">{{ errors.itemCode }}</p>
          </div>

          <!-- Description -->
          <div class="flex flex-col gap-1.5">
            <label class="text-xs font-semibold text-black/55">Description <span class="text-red-500">*</span></label>
            <input
              v-model="form.description"
              @blur="touched.description = true"
              type="text"
              class="h-9 rounded-lg border px-3 text-sm focus:outline-none focus:ring-2 transition"
              :class="errors.description
                ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
                : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15'"
            />
            <p v-if="errors.description" class="text-xs text-red-500">{{ errors.description }}</p>
          </div>

          <!-- Serial No -->
          <div class="flex flex-col gap-1.5">
            <label class="text-xs font-semibold text-black/55">Serial No <span class="text-red-500">*</span></label>
            <input
              v-model="form.serialNo"
              @blur="touched.serialNo = true"
              type="text"
              placeholder="e.g. SN-2024-0041"
              class="h-9 rounded-lg border px-3 text-sm font-mono focus:outline-none focus:ring-2 transition"
              :class="errors.serialNo
                ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
                : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15'"
            />
            <p v-if="errors.serialNo" class="text-xs text-red-500">{{ errors.serialNo }}</p>
          </div>
        </div>
      </div>

      <!-- Section: Schedule & Location -->
      <div class="px-6 py-5 border-b border-black/6">
        <h2 class="text-xs font-semibold text-black/40 uppercase tracking-widest mb-4">Schedule & Location</h2>
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
          <!-- Region -->
          <div class="flex flex-col gap-1.5">
            <label class="text-xs font-semibold text-black/55">Region <span class="text-red-500">*</span></label>
            <select
              v-model="form.region"
              @blur="touched.region = true"
              class="h-9 rounded-lg border px-3 text-sm bg-white focus:outline-none focus:ring-2 transition"
              :class="[
                !form.region ? 'text-black/30' : 'text-black',
                errors.region
                  ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
                  : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15'
              ]">
              <option value="" disabled>Select region</option>
              <option v-for="r in regions" :key="r" :value="r">{{ r }}</option>
            </select>
            <p v-if="errors.region" class="text-xs text-red-500">{{ errors.region }}</p>
          </div>

          <!-- Start Date -->
          <div class="flex flex-col gap-1.5">
            <div class="flex items-center justify-between gap-2">
              <label class="text-xs font-semibold text-black/55">Start Date <span class="text-red-500">*</span></label>
              <span v-if="isContractSigned" class="inline-flex items-center gap-1 text-[10px] font-medium text-slate-500">
                <Lock class="w-3 h-3 text-slate-400" />
                Locked
              </span>
            </div>
            <input
              v-model="form.startDate"
              @blur="touched.startDate = true"
              type="date"
              :disabled="isContractSigned"
              :readonly="isContractSigned"
              :aria-readonly="isContractSigned ? 'true' : undefined"
              class="h-9 rounded-lg border px-3 text-sm focus:outline-none focus:ring-2 transition"
              :class="isContractSigned
                ? 'border-slate-200 bg-slate-50 text-slate-500 cursor-not-allowed'
                : errors.startDate
                  ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
                  : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15'"
            />
            <p v-if="errors.startDate" class="text-xs text-red-500">{{ errors.startDate }}</p>
          </div>

          <!-- End Date -->
          <div class="flex flex-col gap-1.5">
            <div class="flex items-center justify-between gap-2">
              <label class="text-xs font-semibold text-black/55">End Date <span class="text-red-500">*</span></label>
              <span v-if="isContractSigned" class="inline-flex items-center gap-1 text-[10px] font-medium text-slate-500">
                <Lock class="w-3 h-3 text-slate-400" />
                Locked
              </span>
            </div>
            <input
              v-model="form.endDate"
              @blur="touched.endDate = true"
              type="date"
              :disabled="isContractSigned"
              :readonly="isContractSigned"
              :aria-readonly="isContractSigned ? 'true' : undefined"
              class="h-9 rounded-lg border px-3 text-sm focus:outline-none focus:ring-2 transition"
              :class="isContractSigned
                ? 'border-slate-200 bg-slate-50 text-slate-500 cursor-not-allowed'
                : errors.endDate
                  ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
                  : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15'"
            />
            <p v-if="errors.endDate" class="text-xs text-red-500">{{ errors.endDate }}</p>
          </div>
        </div>
        <p v-if="isContractSigned" class="mt-3 flex items-center gap-1.5 text-xs text-slate-500 font-montserrat">
          <Lock class="w-3.5 h-3.5 text-slate-400 shrink-0" />
          All contract fields and documents are locked because this contract is already signed.
        </p>
      </div>
      </fieldset>

      <!-- Section: Existing Contract Documents (Read-Only / Append-Only) -->
      <div class="px-6 py-5 border-b border-black/6 bg-slate-50/40">
        <ExistingContractDocs
          :docs="existingDocs"
          :is-contract-signed="isContractSigned"
          @preview="handlePreviewDoc"
        />
      </div>

      <!-- Section: New Amendment Documents -->
      <div v-if="!isContractSigned" class="px-6 py-5 border-b border-black/6">
        <h2 class="text-xs font-semibold text-black/45 uppercase tracking-widest mb-1">New Amendment Documents (Optional)</h2>
        <p class="text-xs text-black/40 font-montserrat mb-4">
          Upload supporting addenda or revised documents. Existing contract files remain intact in the audit trail. Accepted formats: PDF, DOCX · Max 10 MB per file.
        </p>

        <div v-if="newDocs.some(d => d.replacesDocumentId)" class="mb-4 flex flex-wrap gap-2">
          <span
            v-for="doc in newDocs.filter(d => d.replacesDocumentId)"
            :key="doc.id || doc.name"
            class="inline-flex items-center gap-1.5 rounded-full border border-[#2E85D8]/25 bg-[#2E85D8]/8 px-3 py-1 text-xs font-medium text-[#252578]"
          >
            <RefreshCw class="w-3 h-3 text-[#2E85D8]" />
            <span><strong>{{ doc.name }}</strong> will replace <strong>{{ replacedDocName(doc) }}</strong> upon approval</span>
          </span>
        </div>

        <DocumentUpload v-model="newDocs" :onPreview="handlePreviewDoc" :hide-success-badge="true" />
      </div>

      <!-- Footer -->
      <div class="px-6 py-4 flex items-center justify-end gap-3 bg-black/[0.005]">
        <Button variant="outline" @click="handleCancel"
          class="h-9 px-5 text-sm border-black/15 text-black/60 hover:text-black">
          Cancel
        </Button>
        <Button
          @click="handleSubmit"
          :disabled="isContractSigned || loading || isUploadingOrScanFailed"
          class="h-9 px-5 text-sm font-medium shadow-sm"
          :class="isContractSigned
            ? 'bg-slate-200 text-slate-500 cursor-not-allowed hover:bg-slate-200'
            : 'bg-brand-navy hover:bg-brand-dark text-white'"
        >
          <Lock v-if="isContractSigned" class="w-3.5 h-3.5 mr-1.5" />
          {{ isContractSigned ? 'Amendments Locked' : 'Submit Amendment Request' }}
        </Button>
      </div>

    </div>
  </div>

  <ConfirmationDialog
    v-model:open="showConfirm"
    title="Submit Amendment"
    description="Are you sure you want to submit this amendment request? It will be sent to the manager for approval."
    confirm-label="Submit"
    variant="default"
    :loading="loading"
    @confirm="confirmSubmit"
  />
</template>
