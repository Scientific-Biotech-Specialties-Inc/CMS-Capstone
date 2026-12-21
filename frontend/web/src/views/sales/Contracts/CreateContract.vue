<script setup lang="ts">
import { reactive, computed, ref, onMounted, watch } from 'vue'
import { useRouter, useRoute } from 'vue-router'
import { ArrowLeft, Loader2, ScanLine, Sparkles } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { useToast } from '@/composables/useToast'
import { useAuth } from '@/composables/useAuth'
import { useApiCache } from '@/composables/useApiCache'
import { useRiskAssessment } from '@/composables/useRiskAssessment'
import DocumentUpload from './DocumentUpload.vue'
import type { ContractRegion, EquipmentItem, UploadedDoc } from '@/types/contract'
import EquipmentItemsInput from '@/components/shared/EquipmentItemsInput.vue'
import { useCreateContractDraft, emptyCreateContractForm } from '@/composables/useCreateContractDraft'
import OcrImportDialog from '@/views/admin/Contracts/OcrImportDialog.vue'
import type { OcrExtractedData } from '@/types/ocr'
import FormSelect from '@/components/shared/FormSelect.vue'
import { useDocumentUpload } from '@/composables/useDocumentUpload'
import { useContractTypes } from '@/composables/useContractTypes'
import { useSbsiBranches } from '@/composables/useSbsiBranches'
import {
  applyCatalogProductToForm,
  createEmptyEquipmentRow,
  createEquipmentTouchedRow,
  findFirstEmptyEquipmentRowIndex,
  findMatchingProductRowIndex,
  hydrateEquipmentRowWithProduct,
  isEquipmentItemRowValid,
  isRowMissingPrsDetails,
  readPrsContractLink,
  serializeEquipmentItemsForApi,
  usePrsContractHandoff,
  validateEquipmentItemRow,
  type CatalogProduct,
  type EquipmentItemTouched,
} from '@/composables/usePrsContractHandoff'
import ProductCatalogSelect from '@/components/shared/ProductCatalogSelect.vue'
import ProductPlacementDialog from '@/components/shared/ProductPlacementDialog.vue'

import ConfirmationDialog from '@/components/shared/ConfirmationDialog.vue'

const router = useRouter()
const route = useRoute()
const { success, error } = useToast()
const { state: authState, hasPermission } = useAuth()
const { state: cacheState, fetchContracts, invalidateContracts, invalidateRequests } = useApiCache()
const { draft, saveDraft, restoreDraft, clearDraft } = useCreateContractDraft()
let stopDraftWatch: (() => void) | null = null
let skipDraftPersist = false
const { triggerScan } = useRiskAssessment()
const { contractTypes, fetchContractTypes } = useContractTypes()
const { branches: sbsiBranches, fetchBranches: fetchSbsiBranches } = useSbsiBranches()
const { fetchPrsPrefill } = usePrsContractHandoff()

const canUseOcr = computed(() => hasPermission('cms.ai.ocr'))
const canUseRiskAssessment = computed(() => hasPermission('cms.ai.risk_assessment'))
const canUseContractGenerator = computed(() => hasPermission('cms.ai.contract_generator'))

const ocrOpen = ref(false)
const { detectType: detectOcrDocType, validate: validateOcrDoc, uploadFile: uploadOcrDoc } = useDocumentUpload()

const activePartnerNames = computed(() => {
  return vendorOptions.value.filter(v => v.status !== 'Suspended').map(v => v.name)
})

function attachOcrFile(file: File) {
  // Only PDF/DOCX are supported as contract documents; OCR also accepts
  // images, which can't be represented as an UploadedDoc, so skip those.
  const type = detectOcrDocType(file)
  if (!type) return
  if (validateOcrDoc(file, contractDocs.value)) return

  const previewUrl = type === 'pdf' ? URL.createObjectURL(file) : ''
  const newDoc: UploadedDoc = {
    file,
    name: file.name,
    size: file.size,
    type,
    previewUrl,
    uploadStatus: 'uploading',
  }
  contractDocs.value = [...contractDocs.value, newDoc]
  const index = contractDocs.value.length - 1

  uploadOcrDoc(newDoc, (patch) => {
    if (!contractDocs.value[index]) return
    const updated = [...contractDocs.value]
    updated[index] = { ...updated[index], ...patch }
    contractDocs.value = updated
  })
}

function handleOcrSuccess(data: OcrExtractedData, file: File) {
  if (data.business_partner) {
    form.businessPartner = data.business_partner
    touched.businessPartner = true
  }
  if (data.category) {
    form.category = data.category
    touched.category = true
  }
  if (data.start_date) {
    form.startDate = data.start_date
    touched.startDate = true
  }
  if (data.end_date) {
    form.endDate = data.end_date
    touched.endDate = true
  }
  if (data.description) {
    const first = form.equipmentItems[0] ?? createEmptyEquipmentRow()
    if (!first.fromPrs) {
      form.description = data.description
      form.equipmentItems = [{ ...first, description: data.description }, ...form.equipmentItems.slice(1)]
      touched.description = true
      if (!equipmentTouched.value[0]) {
        equipmentTouched.value[0] = createEquipmentTouchedRow()
      }
      equipmentTouched.value[0].description = true
    }
  }
  if (data.contract_value && Number(data.contract_value) > 0) {
    form.contractValue = String(data.contract_value)
    form.noMonetaryValue = false
    touched.contractValue = true
  }
  attachOcrFile(file)
}
const loading      = ref(false)
const showConfirm  = ref(false)
const showGenerateConfirm = ref(false)
const generatingContract = ref(false)
const contractDocs = ref<UploadedDoc[]>([])

const today = new Date().toISOString().split('T')[0]
const maxDate = (() => {
  const d = new Date()
  d.setFullYear(d.getFullYear() + 100)
  return d.toISOString().split('T')[0]
})()
const minDate = '1999-01-01'

interface FormState {
  businessPartner: string
  category:        string
  itemCode:        string
  description:     string
  serialNo:        string
  sbuNumber:       string
  sbsiBranch:      string
  equipmentName:   string
  brand:           string
  model:           string
  equipmentItems:  EquipmentItem[]
  region:          ContractRegion | ''
  startDate:       string
  endDate:         string
  contractValue:   string
  noMonetaryValue: boolean
  prsActivityId:   number | ''
  productId?: number
  prsInstitutionId?: number
  prsBranchId?: number
}

const form = reactive<FormState>({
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
  equipmentItems:  [createEmptyEquipmentRow()],
  region:          '',
  startDate:       '',
  endDate:         '',
  contractValue:   '',
  noMonetaryValue: false,
  prsActivityId:   '',
})

const touched = reactive<Record<keyof FormState, boolean>>({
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
  equipmentItems:  false,
  region:          false,
  startDate:       false,
  endDate:         false,
  contractValue:   false,
  noMonetaryValue: false,
  prsActivityId:   false,
  productId:       false,
  prsInstitutionId: false,
  prsBranchId:     false,
})

const serverErrors = reactive({
  serialNo: '',
  itemCode: '',
  sbuNumber: '',
  contractValue: '',
})

watch(() => form.serialNo, () => { serverErrors.serialNo = '' })
watch(() => form.itemCode, () => { serverErrors.itemCode = '' })
watch(() => form.sbuNumber, () => { serverErrors.sbuNumber = '' })
watch(() => form.contractValue, () => { serverErrors.contractValue = '' })
watch(() => form.noMonetaryValue, (checked) => {
  if (checked) {
    form.contractValue = ''
    serverErrors.contractValue = ''
  }
})

const parsedContractValue = computed<number | null>(() => {
  const raw = String(form.contractValue ?? '').replace(/[,\s₱]|PHP/gi, '')
  if (!raw) return null
  const num = Number(raw)
  return Number.isFinite(num) ? num : NaN
})

const isVerifiedPartner = computed(() => {
  const name = String(form.businessPartner || '').trim().toLowerCase()
  if (!name) return false
  return vendorOptions.value.some(v => v.name.toLowerCase() === name && v.status !== 'Suspended')
})

const errors = computed(() => ({
  businessPartner: touched.businessPartner && !String(form.businessPartner || '').trim()
    ? 'Business partner is required.'
    : touched.businessPartner && suspendedVendorMatch.value
    ? 'This vendor is suspended and cannot be assigned to a new contract.'
    : touched.businessPartner && vendorOptions.value.length > 0 && !isVerifiedPartner.value
    ? 'Contract must be created with an existing verified Business Partner.'
    : '',
  category:        touched.category        && !form.category                  ? 'Category is required.' : '',
  itemCode:        touched.itemCode        && !String(form.itemCode || '').trim()
    ? 'Item code is required.'
    : touched.itemCode && !/^ITM-\d{4}$/.test(String(form.itemCode || '').trim())
    ? 'Item code must start with ITM- followed by 4 digits (e.g., ITM-0041).'
    : serverErrors.itemCode || '',
  description:     touched.description     && !String(form.description || '').trim()        ? 'Description is required.' : '',
  serialNo:        touched.serialNo        && !String(form.serialNo || '').trim()
    ? 'Serial number is required.'
    : touched.serialNo && !/^SN-\d{4}-\d{4}$/.test(String(form.serialNo || '').trim())
    ? 'Serial number must be in the format SN-YYYY-xxxx (e.g., SN-2024-0041).'
    : serverErrors.serialNo || '',
  sbuNumber:       touched.sbuNumber       && !String(form.sbuNumber || '').trim()
    ? 'SBU number is required.'
    : touched.sbuNumber && !/^SBU-\d{3}$/.test(String(form.sbuNumber || '').trim())
    ? 'SBU number must start with SBU- followed by 3 digits (e.g., SBU-001).'
    : serverErrors.sbuNumber || '',
  sbsiBranch:      touched.sbsiBranch      && !form.sbsiBranch                ? 'SBSI branch is required.' : '',
  brand:           touched.brand           && !String(form.brand || '').trim() ? 'Brand is required.' : '',
  model:           touched.model           && !String(form.model || '').trim() ? 'Model is required.' : '',
  region:          touched.region          && !form.region                    ? 'Region is required.' : '',
  startDate:       touched.startDate       && !form.startDate
    ? 'Start date is required.'
    : touched.startDate && form.startDate < minDate
    ? 'Start date cannot be before 1999.'
    : touched.startDate && form.startDate > maxDate
    ? 'Start date cannot exceed 100 years from today.'
    : '',
  endDate:         touched.endDate && !form.endDate
    ? 'End date is required.'
    : touched.endDate && form.endDate > maxDate
    ? 'End date cannot exceed 100 years from today.'
    : touched.endDate && form.startDate && form.endDate <= form.startDate
    ? 'End date must be after start date.'
    : '',
  contractValue: form.noMonetaryValue
    ? ''
    : touched.contractValue && parsedContractValue.value === null
    ? 'Contract value is required (or mark as no fixed monetary value).'
    : touched.contractValue && (parsedContractValue.value === null || Number.isNaN(parsedContractValue.value) || parsedContractValue.value <= 0)
    ? 'Enter a valid amount greater than 0.'
    : serverErrors.contractValue || '',
}))

// Sourced from contract-management's contract_categories lookup table
// (fetched on mount) rather than hardcoded, so new contract types become
// selectable without a frontend code change.
const categories = computed(() => contractTypes.value)

const regions: ContractRegion[] = ['Luzon', 'Visayas', 'Mindanao']

const equipmentTouched = ref<EquipmentItemTouched[]>([createEquipmentTouchedRow()])

watch(
  () => form.equipmentItems,
  (items) => {
    const first = items[0]
    form.productId = first?.productId ?? undefined
    form.itemCode = first?.itemCode ?? ''
    form.description = first?.description ?? ''
    form.serialNo = first?.serialNo ?? ''
    form.sbuNumber = first?.sbuNumber ?? ''
    form.equipmentName = first?.equipmentName ?? ''
    form.brand = first?.brand ?? ''
    form.model = first?.model ?? ''
    while (equipmentTouched.value.length < items.length) {
      equipmentTouched.value.push(createEquipmentTouchedRow())
    }
  },
  { deep: true }
)

const equipmentErrors = computed(() =>
  form.equipmentItems.map((item, idx) =>
    validateEquipmentItemRow(
      item,
      equipmentTouched.value[idx] ?? createEquipmentTouchedRow(),
      idx === 0 ? serverErrors : undefined,
    )
  )
)

function handleEquipmentBlur(index: number, field: keyof EquipmentItem) {
  if (
    field === 'itemCode'
    || field === 'description'
    || field === 'serialNo'
    || field === 'sbuNumber'
    || field === 'brand'
    || field === 'model'
  ) {
    if (!equipmentTouched.value[index]) {
      equipmentTouched.value[index] = createEquipmentTouchedRow()
    }
    equipmentTouched.value[index][field] = true
  }
}

function handleAddEquipmentRow() {
  equipmentTouched.value.push(createEquipmentTouchedRow())
}

function handleRemoveEquipmentRow(index: number) {
  equipmentTouched.value.splice(index, 1)
}

function handleClearPrsRow(index: number) {
  equipmentTouched.value[index] = createEquipmentTouchedRow()
}

function handleProductClear() {
  const first = form.equipmentItems[0]
  if (first && (first.fromPrs || first.productId)) {
    form.equipmentItems = [createEmptyEquipmentRow(), ...form.equipmentItems.slice(1)]
    equipmentTouched.value[0] = createEquipmentTouchedRow()
  }
  form.productId = undefined
}

const pendingCatalogProduct = ref<CatalogProduct | null>(null)
const pendingDuplicateRowIndex = ref(-1)
const showProductPlacementDialog = ref(false)

function handleProductSelect(p: CatalogProduct) {
  const matchIdx = findMatchingProductRowIndex(form.equipmentItems, p)
  if (matchIdx >= 0 && isRowMissingPrsDetails(form.equipmentItems[matchIdx]!)) {
    hydrateEquipmentRowWithProduct(form, matchIdx, p)
    return
  }
  if (findFirstEmptyEquipmentRowIndex(form.equipmentItems) >= 0) {
    applyCatalogProductToForm(form, p, 'fill-empty')
    return
  }
  pendingDuplicateRowIndex.value = matchIdx
  pendingCatalogProduct.value = p
  showProductPlacementDialog.value = true
}

function handleAddProductAsNewRow() {
  if (!pendingCatalogProduct.value) return
  applyCatalogProductToForm(form, pendingCatalogProduct.value, 'append')
  pendingCatalogProduct.value = null
  pendingDuplicateRowIndex.value = -1
  showProductPlacementDialog.value = false
}

function handleReplaceFirstProduct() {
  if (!pendingCatalogProduct.value) return
  applyCatalogProductToForm(form, pendingCatalogProduct.value, 'replace-first')
  pendingCatalogProduct.value = null
  pendingDuplicateRowIndex.value = -1
  showProductPlacementDialog.value = false
}

function touchAll() {
  (Object.keys(touched) as (keyof FormState)[]).forEach(k => { touched[k] = true })
  equipmentTouched.value = form.equipmentItems.map(() => createEquipmentTouchedRow(true))
}

function isValid() {
  return (
    String(form.businessPartner || '').trim() &&
    !suspendedVendorMatch.value &&
    (vendorOptions.value.length === 0 || isVerifiedPartner.value) &&
    form.category &&
    form.sbsiBranch &&
    form.equipmentItems.length > 0 &&
    form.equipmentItems.every(item => isEquipmentItemRowValid(item)) &&
    form.region &&
    form.startDate && form.startDate >= minDate && form.startDate <= maxDate &&
    form.endDate && form.endDate <= maxDate &&
    form.endDate > form.startDate &&
    (form.noMonetaryValue || (parsedContractValue.value !== null && Number.isFinite(parsedContractValue.value) && parsedContractValue.value > 0))
  )
}

const isUploadingOrScanFailed = computed(() => {
  return contractDocs.value.some(d => d.uploadStatus === 'uploading' || d.uploadStatus === 'scanning' || d.uploadStatus === 'error')
})

function getApiErrorMessage(data: any) {
  if (data?.errors && typeof data.errors === 'object') {
    const firstError = Object.values(data.errors).flat().find(Boolean)
    if (firstError) return String(firstError)
  }

  return data?.message ?? 'Something went wrong.'
}

function handleGenerateContract() {
  touchAll()
  if (!isValid()) {
    error('Missing Required Information', 'Please complete all required fields with valid values before generating a contract.')
    return
  }
  showGenerateConfirm.value = true
}

async function confirmGenerateContract() {
  generatingContract.value = true
  saveDraft(form, contractDocs.value, 'sales', { ownerUserId: authState.user?.id ?? null })
  await new Promise(resolve => setTimeout(resolve, 250))
  showGenerateConfirm.value = false
  router.push('/sales/contracts/editor')
  generatingContract.value = false
}

function handleSubmit() {
  touchAll()
  if (!isValid()) return
  showConfirm.value = true
}

async function confirmSubmit() {
  loading.value = true
  showConfirm.value = false
  try {
    // Ensure all attached documents are uploaded to backend before creating the contract
    for (const doc of contractDocs.value) {
      const isMongoId = doc.id && /^[0-9a-fA-F]{24}$/.test(doc.id)
      if (!isMongoId && doc.file) {
        await uploadOcrDoc(doc, (patch) => {
          Object.assign(doc, patch)
        })
        if (doc.uploadStatus === 'error' || !doc.id) {
          error('Document upload failed', doc.errorMessage || `Could not upload document "${doc.name}".`)
          loading.value = false
          return
        }
      }
    }

    const validDocIds = contractDocs.value
      .filter(d => d.id && /^[0-9a-fA-F]{24}$/.test(d.id))
      .map(d => d.id as string)

    const draftId = contractDocs.value.find(doc => doc.type === 'pdf' && doc.id && validDocIds.includes(doc.id))?.id
    if (!draftId) {
      error('Draft PDF required', 'Upload a draft PDF before submitting the contract.')
      return
    }

    const payload = {
      bp_name:       form.businessPartner,
      category:      form.category,
      item_code:     form.itemCode,
      description:   form.description,
      serial_number: form.serialNo,
      sbu_number:    form.sbuNumber,
      sbsi_branch:   form.sbsiBranch,
      equipment_name: String(form.equipmentItems[0]?.equipmentName || '').trim() || null,
      brand:         String(form.equipmentItems[0]?.brand || '').trim(),
      model:         String(form.equipmentItems[0]?.model || '').trim(),
      equipment_items: serializeEquipmentItemsForApi(form.equipmentItems),
      region:        form.region,
      start_date:    form.startDate,
      end_date:      form.endDate,
      contract_value: form.noMonetaryValue ? null : parsedContractValue.value,
      document_ids:  validDocIds,
      draft_document_id: draftId,
      prs_activity_id: form.prsActivityId ? Number(form.prsActivityId) : null,
      product_id: form.productId,
      prs_institution_id: form.prsInstitutionId,
      prs_branch_id: form.prsBranchId,
    }

    const res = await fetch(`${import.meta.env.VITE_CONTRACT_API_URL}/contracts`, {
      method: 'POST',
      headers: {
        'Content-Type': 'application/json',
        'Accept': 'application/json',
        'Authorization': `Bearer ${authState.token}`,
      },
      body: JSON.stringify(payload),
    })

    const data = await res.json().catch(() => ({}))

    if (!res.ok) {
      if (data?.errors?.serial_number) {
        serverErrors.serialNo = Array.isArray(data.errors.serial_number) ? data.errors.serial_number[0] : String(data.errors.serial_number)
      }
      if (data?.errors?.item_code) {
        serverErrors.itemCode = Array.isArray(data.errors.item_code) ? data.errors.item_code[0] : String(data.errors.item_code)
      }
      if (data?.errors?.sbu_number) {
        serverErrors.sbuNumber = Array.isArray(data.errors.sbu_number) ? data.errors.sbu_number[0] : String(data.errors.sbu_number)
      }
      if (data?.errors?.contract_value) {
        serverErrors.contractValue = Array.isArray(data.errors.contract_value) ? data.errors.contract_value[0] : String(data.errors.contract_value)
      }
      error('Failed to create contract', getApiErrorMessage(data))
      return
    }

    const newContractId = String(data.data.contract_id)

    // US-026: trigger the AI Risk Assessment RAG pipeline only if the user
    // uploaded a document and has the feature enabled via permissions.
    // Advisory only — never blocks contract creation itself.
    const hasUploadedDocument = contractDocs.value.some(d => !!d.id)
    if (hasUploadedDocument && canUseRiskAssessment.value) {
      triggerScan(newContractId).catch(() => {
        // Best-effort: a failed scan trigger shouldn't block the user from
        // proceeding to their newly created contract.
      })
    }

    skipDraftPersist = true
    stopDraftWatch?.()
    contractDocs.value = []
    Object.assign(form, emptyCreateContractForm())
    clearDraft()
    invalidateContracts()
    invalidateRequests()
    success('Contract Created', 'Contract has been saved successfully.')
    router.push(`/sales/contracts/${newContractId}`)
  } catch {
    error('Network error', 'Could not reach the server. Please try again.')
  } finally {
    loading.value = false
  }
}

import { onClickOutside } from '@vueuse/core'

interface VendorOption { name: string; status: string }
const vendorOptions = ref<VendorOption[]>([])

async function fetchPartnerNames() {
  try {
    const apiBase = import.meta.env.VITE_VENDOR_API_URL || '/api/vendor'
    const headers = {
      'Authorization': `Bearer ${authState.token || ''}`,
      'Accept': 'application/json'
    }
    const [resP, resS] = await Promise.all([
      fetch(`${apiBase}/partners?per_page=100`, { headers }),
      fetch(`${apiBase}/suppliers?per_page=100`, { headers })
    ])
    const vendors: VendorOption[] = []
    if (resP.ok) {
      const json = await resP.json()
      vendors.push(...(json.data || []).map((p: any) => ({ name: p.partner_name, status: p.status })))
    }
    if (resS.ok) {
      const json = await resS.json()
      vendors.push(...(json.data || []).map((s: any) => ({ name: s.supplier_name, status: s.status })))
    }
    const seen = new Set<string>()
    vendorOptions.value = vendors.filter(v => {
      const key = v.name.toLowerCase()
      if (seen.has(key)) return false
      seen.add(key)
      return true
    })
  } catch (err) {
    console.error('Failed to fetch partner names:', err)
  }
}

onMounted(() => {
  document.body.style.pointerEvents = 'auto'
  document.body.style.overflow = ''

  fetchPartnerNames()
  fetchContractTypes()
  fetchSbsiBranches()
  if (!cacheState.contracts) {
    fetchContracts().catch(() => {})
  }

  // 1. Restore draft if active
  if (draft.active && (draft.role === 'sales' || !draft.role)) {
    const saved = restoreDraft(authState.user?.id)
    if (saved) {
      Object.assign(form, saved.form)
      contractDocs.value = [...saved.docs]
    }
  }
  stopDraftWatch = watch([form, contractDocs], () => {
    if (skipDraftPersist) return
    saveDraft(form, contractDocs.value, 'sales', { ownerUserId: authState.user?.id ?? null })
  }, { deep: true })

  // 2. Otherwise auto-populate fields from PRS integration query params
  const link = readPrsContractLink(route.query)
  if (link.prsActivityId) {
    form.prsActivityId = link.prsActivityId
  }
  const partnerParam = route.query.partner
  if (partnerParam) {
    form.businessPartner = String(partnerParam)
  }
  const bpNameParam = route.query.bp_name
  if (bpNameParam) {
    form.businessPartner = String(bpNameParam)
  }
  if (link.sbuNumber) form.sbuNumber = link.sbuNumber
  const itemCodeParam = route.query.item_code
  if (typeof itemCodeParam === 'string' && /^ITM-\d{4}$/.test(itemCodeParam)) {
    form.itemCode = String(itemCodeParam)
  }
  const descParam = route.query.description
  if (descParam) {
    form.description = String(descParam)
  }
  form.prsInstitutionId = link.prsInstitutionId ?? form.prsInstitutionId
  form.prsBranchId = link.prsBranchId ?? form.prsBranchId
  const idsToFetch = link.productIds.length > 0 ? link.productIds : (form.productId ? [form.productId] : [])
  if (idsToFetch.length > 0) void selectCatalogProducts(idsToFetch)
})

async function selectCatalogProducts(productIds: number[]) {
  const primaryId = productIds[0]
  if (!primaryId) return
  form.productId = primaryId
  try {
    const prefill = await fetchPrsPrefill(productIds)
    if (!prefill || form.productId !== primaryId) return
    Object.assign(form, prefill.primary)
    form.equipmentItems = prefill.equipmentItems
  } catch {
    if (form.productId === primaryId) {
      form.productId = undefined
      error('Could not load the PRS product.')
    }
  }
}

function previewDocument(doc: UploadedDoc) {
  if (!doc.id) return
  saveDraft(form, contractDocs.value, 'sales', { ownerUserId: authState.user?.id ?? null })
  router.push({
    path: `/sales/contracts/preview/documents/${doc.id}`,
    query: {
      from: 'create',
      role: 'sales',
      docName: doc.name,
      docSize: String(doc.size),
      docType: doc.type,
    }
  })
}

const showSuggestions = ref(false)
const suggestionsContainer = ref<HTMLElement | null>(null)

const partnerSuggestions = computed(() => {
  const query = String(form.businessPartner || '').trim().toLowerCase()
  const available = vendorOptions.value.filter(v => v.status !== 'Suspended')
  if (!query) return available.map(v => v.name)
  return available.filter(v => v.name.toLowerCase().includes(query)).map(v => v.name)
})

const suspendedVendorMatch = computed(() => {
  const name = String(form.businessPartner || '').trim().toLowerCase()
  if (!name) return false
  return vendorOptions.value.some(v => v.name.toLowerCase() === name && v.status === 'Suspended')
})

function selectSuggestion(name: string) {
  form.businessPartner = name
  showSuggestions.value = false
  touched.businessPartner = true
}

onClickOutside(suggestionsContainer, () => {
  showSuggestions.value = false
})
</script>

<template>
  <div class="p-8 space-y-6">

    <!-- Header -->
    <div class="flex items-center gap-4">
      <button @click="router.push('/sales/contracts')"
        class="flex items-center justify-center w-9 h-9 rounded-lg border border-black/10 bg-white hover:bg-black/4 text-black/50 hover:text-black transition shrink-0">
        <ArrowLeft class="w-4 h-4" />
      </button>
      <div class="flex-1">
        <h1 class="text-xl font-semibold text-black">Create New Contract</h1>
        <p class="text-sm text-black/40 mt-0.5">Fill in the details below to create a new contract.</p>
      </div>

      <Button v-if="canUseOcr" @click="ocrOpen = true" variant="outline"
        class="h-9 px-4 text-sm border-black/15 text-brand-navy hover:text-brand-dark hover:bg-black/2 flex items-center gap-2">
        <ScanLine class="w-4 h-4 text-brand-navy" />
        Fill with OCR
      </Button>

      <Button v-if="canUseContractGenerator" @click="handleGenerateContract" variant="outline"
        :disabled="generatingContract"
        class="h-9 px-4 text-sm border-brand-navy/30 text-brand-navy hover:text-brand-dark hover:bg-brand-navy/5 flex items-center gap-2 font-medium shadow-xs disabled:opacity-60 disabled:cursor-not-allowed">
        <Loader2 v-if="generatingContract" class="w-4 h-4 animate-spin text-brand-navy" />
        <Sparkles v-else class="w-4 h-4 text-brand-navy" />
        {{ draft.generatedDoc ? 'Edit Generated Contract' : 'Generate Contract' }}
      </Button>
    </div>

    <!-- Form card -->
    <div class="bg-white rounded-lg border border-black/8 shadow-sm overflow-hidden">

      <!-- Section: Contract Info -->
      <div class="px-6 py-5 border-b border-black/6">
        <h2 class="text-xs font-semibold text-black/40 uppercase tracking-widest mb-4">Contract Info</h2>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">

          <!-- Business Partner -->
          <div class="flex flex-col gap-1.5">
            <label class="text-xs font-semibold text-black/55">Business Partner <span class="text-red-500">*</span></label>
            <div class="relative w-full" ref="suggestionsContainer">
              <input
                v-model="form.businessPartner"
                @focus="showSuggestions = true"
                @blur="touched.businessPartner = true"
                type="text"
                placeholder="e.g. Globe Telecom"
                class="h-9 rounded-lg border px-3 text-sm placeholder:text-black/25 focus:outline-none focus:ring-2 transition w-full"
                :class="errors.businessPartner
                  ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
                  : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15'"
              />
              <div
                v-if="showSuggestions && partnerSuggestions.length > 0"
                class="absolute left-0 right-0 top-[calc(100%+4px)] z-50 max-h-48 overflow-y-auto bg-white border border-black/8 rounded-lg shadow-lg py-1 font-poppins divide-y divide-black/[0.04]"
              >
                <button
                  v-for="name in partnerSuggestions"
                  :key="name"
                  type="button"
                  @click="selectSuggestion(name)"
                  class="w-full text-left px-3.5 py-2 text-xs text-black/75 hover:bg-black/[0.03] hover:text-brand-blue font-medium transition-colors"
                >
                  {{ name }}
                </button>
              </div>
            </div>
            <p v-if="errors.businessPartner" class="text-xs text-red-500">{{ errors.businessPartner }}</p>
          </div>

          <!-- Category -->
          <div class="flex flex-col gap-1.5">
            <label class="text-xs font-semibold text-black/55">Category <span class="text-red-500">*</span></label>
            <FormSelect
              v-model="form.category"
              :options="categories"
              placeholder="Select category"
              :error="!!errors.category"
              @blur="touched.category = true"
            />
            <p v-if="errors.category" class="text-xs text-red-500">{{ errors.category }}</p>
          </div>

          <!-- Contract Value (PHP) -->
          <div class="flex flex-col gap-1.5 md:col-span-2">
            <div class="flex items-center justify-between gap-2">
              <label class="text-xs font-semibold text-black/55">
                Contract Value (PHP) <span v-if="!form.noMonetaryValue" class="text-red-500">*</span>
              </label>
              <label class="inline-flex items-center gap-1.5 text-xs text-black/55 cursor-pointer select-none">
                <input
                  v-model="form.noMonetaryValue"
                  type="checkbox"
                  class="rounded border-black/20 text-brand-navy focus:ring-brand-blue"
                />
                No fixed monetary value (e.g., MOU / Rate Card)
              </label>
            </div>
            <div class="relative">
              <span class="absolute left-3 top-1/2 -translate-y-1/2 text-xs font-semibold text-black/40 select-none">₱</span>
              <input
                v-model="form.contractValue"
                @blur="touched.contractValue = true"
                :disabled="form.noMonetaryValue"
                type="number"
                min="0.01"
                step="0.01"
                placeholder="e.g. 500000.00"
                class="h-9 w-full rounded-lg border pl-7 pr-3 text-sm placeholder:text-black/25 focus:outline-none focus:ring-2 transition tabular-nums disabled:bg-black/4 disabled:text-black/35 disabled:cursor-not-allowed"
                :class="errors.contractValue
                  ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
                  : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15'"
              />
            </div>
            <p v-if="errors.contractValue" class="text-xs text-red-500">{{ errors.contractValue }}</p>
            <p v-else-if="form.noMonetaryValue" class="text-[11px] text-black/45">
              Saved without a fixed PHP value (shown as “No Value Set” in Contract Margins). Generate Contract will draft explicit non-monetary MOU / Rate Card wording.
            </p>
          </div>

        </div>
      </div>

      <!-- Section: Item Details -->
      <div class="px-6 py-5 border-b border-black/6">
        <h2 class="text-xs font-semibold text-black/40 uppercase tracking-widest mb-4">Item Details</h2>
        <ProductCatalogSelect
          :selected-product-id="form.productId"
          @select="handleProductSelect"
          @clear="handleProductClear"
        />
        <div class="grid grid-cols-1 md:grid-cols-4 gap-4">
          <!-- Item Code, Description, Serial No, SBU Number, Equipment / Machine Name, Brand, Model (Repeatable Rows) -->
          <EquipmentItemsInput
            v-model="form.equipmentItems"
            :errors="equipmentErrors"
            size="md"
            @blur-field="handleEquipmentBlur"
            @add-row="handleAddEquipmentRow"
            @remove-row="handleRemoveEquipmentRow"
            @clear-prs="handleClearPrsRow"
          />
        </div>
      </div>

      <!-- Section: Schedule & Location -->
      <div class="px-6 py-5 border-b border-black/6">
        <h2 class="text-xs font-semibold text-black/40 uppercase tracking-widest mb-4">Schedule & Location</h2>
        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-4">

          <!-- SBSI Branch -->
          <div class="flex flex-col gap-1.5">
            <label class="text-xs font-semibold text-black/55">SBSI Branch <span class="text-red-500">*</span></label>
            <FormSelect
              v-model="form.sbsiBranch"
              :options="sbsiBranches"
              placeholder="Select branch"
              :error="!!errors.sbsiBranch"
              @blur="touched.sbsiBranch = true"
            />
            <p v-if="errors.sbsiBranch" class="text-xs text-red-500">{{ errors.sbsiBranch }}</p>
          </div>

          <!-- Region -->
          <div class="flex flex-col gap-1.5">
            <label class="text-xs font-semibold text-black/55">Region <span class="text-red-500">*</span></label>
            <FormSelect
              v-model="form.region"
              :options="regions"
              placeholder="Select region"
              :error="!!errors.region"
              @blur="touched.region = true"
            />
            <p v-if="errors.region" class="text-xs text-red-500">{{ errors.region }}</p>
          </div>

          <!-- Start Date -->
          <div class="flex flex-col gap-1.5">
            <label class="text-xs font-semibold text-black/55">Start Date <span class="text-red-500">*</span></label>
            <input
              v-model="form.startDate"
              @blur="touched.startDate = true"
              type="date"
              :min="minDate"
              :max="maxDate"
              class="h-9 rounded-lg border px-3 text-sm focus:outline-none focus:ring-2 transition"
              :class="errors.startDate
                ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
                : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15'"
            />
            <p v-if="errors.startDate" class="text-xs text-red-500">{{ errors.startDate }}</p>
          </div>

          <!-- End Date -->
          <div class="flex flex-col gap-1.5">
            <label class="text-xs font-semibold text-black/55">End Date <span class="text-red-500">*</span></label>
            <input
              v-model="form.endDate"
              @blur="touched.endDate = true"
              type="date"
              :min="form.startDate || today"
              :max="maxDate"
              class="h-9 rounded-lg border px-3 text-sm focus:outline-none focus:ring-2 transition"
              :class="errors.endDate
                ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
                : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15'"
            />
            <p v-if="errors.endDate" class="text-xs text-red-500">{{ errors.endDate }}</p>
          </div>

        </div>
      </div>

      <!-- Section: Documents -->
      <div class="px-6 py-5 border-b border-black/6">
        <h2 class="text-xs font-semibold text-black/40 uppercase tracking-widest mb-1">Documents</h2>
        <p class="text-xs text-black/35 mb-4">Attach all documents. Accepted formats: PDF, DOCX · Max 10 MB per file.</p>
        <p class="mb-4 text-sm text-slate-600">Upload the contract draft as a PDF. The first PDF will be sent for approval.</p>
        <DocumentUpload v-model="contractDocs" :on-preview="previewDocument" />
      </div>

      <!-- Footer -->
      <div class="px-6 py-4 flex items-center justify-end gap-3">
        <Button variant="outline" @click="clearDraft(); router.push('/sales/contracts')"
          class="h-9 px-5 text-sm border-black/15 text-black/60 hover:text-black">
          Cancel
        </Button>
        <Button @click="handleSubmit" :disabled="loading || isUploadingOrScanFailed"
          class="h-9 px-5 text-sm bg-brand-navy hover:bg-brand-dark text-white shadow-sm disabled:opacity-50 disabled:cursor-not-allowed gap-2">
          <Loader2 v-if="loading" class="w-4 h-4 animate-spin" />
          {{ loading ? 'Creating…' : 'Create Contract' }}
        </Button>
      </div>

    </div>
  </div>



  <ConfirmationDialog
    v-model:open="showConfirm"
    title="Create Contract"
    description="Are you sure you want to create this contract? This will save the contract record to the system."
    confirm-label="Create"
    variant="default"
    :loading="loading"
    @confirm="confirmSubmit"
  />

  <OcrImportDialog
    v-model:open="ocrOpen"
    :candidate-partners="activePartnerNames"
    @success="handleOcrSuccess"
  />


  <ConfirmationDialog
    v-model:open="showGenerateConfirm"
    title="Generate Contract with AI"
    :description="draft.generatedDoc
      ? `Open the Contract Editor to view and customize the generated agreement for ${form.businessPartner || 'this partner'}?`
      : `Generate a formal agreement draft for ${form.businessPartner || 'this partner'} (${form.category || 'Standard'}) using AI? You will be navigated to the contract editor to review and customize the clauses.`"
    :confirm-label="draft.generatedDoc ? 'Open Editor' : 'Generate Contract'"
    variant="ai"
    :loading="generatingContract"
    @confirm="confirmGenerateContract"
  />
  <ProductPlacementDialog
    :open="showProductPlacementDialog"
    :product="pendingCatalogProduct"
    :existing-count="form.equipmentItems.length"
    :duplicate-row-index="pendingDuplicateRowIndex"
    :first-item-label="form.equipmentItems[0]?.equipmentName"
    @update:open="open => { showProductPlacementDialog = open; if (!open) { pendingCatalogProduct = null; pendingDuplicateRowIndex = -1 } }"
    @add-row="handleAddProductAsNewRow"
    @replace-first="handleReplaceFirstProduct"
  />
</template>
