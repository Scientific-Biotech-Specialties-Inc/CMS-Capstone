import { reactive } from 'vue'
import type { ContractRegion, EquipmentItem, UploadedDoc } from '@/types/contract'
import { computeLockedFieldsForRow } from './usePrsContractHandoff'

const DRAFT_STORAGE_KEY = 'cms_create_contract_draft_v1'

function emptyEquipmentRow(): EquipmentItem {
  return {
    productId: null,
    itemCode: '',
    description: '',
    serialNo: '',
    sbuNumber: '',
    equipmentName: '',
    brand: '',
    model: '',
    fromPrs: false,
    lockedFields: [],
  }
}

export interface DraftForm {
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
  equipmentItems?: EquipmentItem[]
  region:          ContractRegion | ''
  startDate:       string
  endDate:         string
  prsActivityId?:  number | ''
  productId?:      number
  prsInstitutionId?: number
  prsBranchId?:    number
  contractValue?:  string
  noMonetaryValue?: boolean
  contractAmount?: string
  paymentTerms?: string
  placeOfExecution?: string
  firstPartySignatoryName?: string
  firstPartySignatoryTitle?: string
  secondPartySignatoryName?: string
  secondPartySignatoryTitle?: string
}

export interface GeneratedDocument {
  title: string
  html: string
}

export interface HeaderFooterConfig {
  headerLeft?: string
  headerRight?: string
  footerLeft?: string
  headerHtml?: string
  footerHtml?: string
  headerLogoUrl?: string
  showPageNumber: boolean
}

export interface Draft {
  active: boolean
  form:   DraftForm
  docs:   UploadedDoc[]
  role:   'sales' | 'manager' | 'admin' | ''
  ownerUserId?: number | string | null
  generatedDoc?: GeneratedDocument | null
  headerFooter?: HeaderFooterConfig | null
  targetContractId?: string
  targetContractDbId?: number
  returnPath?: string
  returnEditMode?: boolean
  amendmentMode?: boolean
  replacesDocumentId?: string | null
  replacesDocumentName?: string | null
}

export function emptyCreateContractForm(): DraftForm {
  return {
    businessPartner: '',
    category: '',
    itemCode: '',
    description: '',
    serialNo: '',
    sbuNumber: '',
    sbsiBranch: '',
    equipmentName: '',
    brand: '',
    model: '',
    equipmentItems: [emptyEquipmentRow()],
    region: '',
    startDate: '',
    endDate: '',
    prsActivityId: '',
    productId: undefined,
    prsInstitutionId: undefined,
    prsBranchId: undefined,
    contractValue: '',
    noMonetaryValue: false,
    contractAmount: '',
    paymentTerms: '',
    placeOfExecution: '',
    firstPartySignatoryName: '',
    firstPartySignatoryTitle: '',
    secondPartySignatoryName: '',
    secondPartySignatoryTitle: '',
  }
}

function emptyForm(): DraftForm {
  return emptyCreateContractForm()
}

function defaultHeaderFooter(): HeaderFooterConfig {
  return {
    headerLeft: 'CONFIDENTIAL CONTRACT AGREEMENT',
    headerRight: 'SBSI CRMS',
    footerLeft: 'Authorized Legal Draft',
    headerHtml: '',
    footerHtml: '',
    headerLogoUrl: '',
    showPageNumber: true,
  }
}

// Module-level singleton hydrated from sessionStorage so refreshing
// Create Contract or Contract Editor retains the user's in-progress inputs.
const draft = reactive<Draft>({
  active: false,
  form: emptyForm(),
  docs: [],
  role: '',
  ownerUserId: null,
  generatedDoc: null,
  targetContractId: undefined,
  targetContractDbId: undefined,
  returnPath: undefined,
  returnEditMode: false,
  amendmentMode: false,
  replacesDocumentId: null,
  replacesDocumentName: null,
  headerFooter: defaultHeaderFooter(),
})

function persistToSession() {
  try {
    if (!draft.active) {
      sessionStorage.removeItem(DRAFT_STORAGE_KEY)
      return
    }
    // Strip non-serializable File blobs and ephemeral blob: URLs; keep already-uploaded doc metadata.
    const serializableDocs = draft.docs
      .filter(d => d.id && d.uploadStatus !== 'error')
      .map(d => ({
        id: d.id,
        name: d.name,
        size: d.size,
        type: d.type,
        uploadStatus: d.uploadStatus === 'uploading' || d.uploadStatus === 'scanning' ? 'success' : d.uploadStatus,
        previewUrl: d.previewUrl?.startsWith('blob:') ? '' : (d.previewUrl || ''),
        category: d.category,
        isCurrentDraft: d.isCurrentDraft,
      }))
    sessionStorage.setItem(DRAFT_STORAGE_KEY, JSON.stringify({
      active: draft.active,
      form: draft.form,
      docs: serializableDocs,
      role: draft.role,
      ownerUserId: draft.ownerUserId ?? null,
      generatedDoc: draft.generatedDoc,
      headerFooter: draft.headerFooter,
      targetContractId: draft.targetContractId,
      targetContractDbId: draft.targetContractDbId,
      returnPath: draft.returnPath,
      returnEditMode: draft.returnEditMode,
      amendmentMode: draft.amendmentMode,
      replacesDocumentId: draft.replacesDocumentId,
      replacesDocumentName: draft.replacesDocumentName,
    }))
  } catch {
    // Ignore storage quota errors
  }
}

function hydrateFromSession() {
  try {
    const raw = sessionStorage.getItem(DRAFT_STORAGE_KEY)
    if (!raw) return
    const saved = JSON.parse(raw)
    if (!saved || !saved.active) return
    draft.form = { ...emptyForm(), ...(saved.form || {}) }
    draft.docs = Array.isArray(saved.docs) ? saved.docs : []
    draft.role = saved.role || ''
    draft.ownerUserId = saved.ownerUserId ?? null
    draft.generatedDoc = saved.generatedDoc ?? null
    draft.headerFooter = saved.headerFooter ? { ...defaultHeaderFooter(), ...saved.headerFooter } : defaultHeaderFooter()
    draft.targetContractId = saved.targetContractId
    draft.targetContractDbId = saved.targetContractDbId
    draft.returnPath = saved.returnPath
    draft.returnEditMode = Boolean(saved.returnEditMode)
    draft.amendmentMode = Boolean(saved.amendmentMode)
    draft.replacesDocumentId = saved.replacesDocumentId ?? null
    draft.replacesDocumentName = saved.replacesDocumentName ?? null
    draft.active = true
  } catch {
    // Ignore corrupted cache
  }
}

hydrateFromSession()

export interface SaveDraftTarget {
  ownerUserId?: number | string | null
  targetContractId?: string
  targetContractDbId?: number
  returnPath?: string
  returnEditMode?: boolean
  amendmentMode?: boolean
  replacesDocumentId?: string | null
  replacesDocumentName?: string | null
}

/**
 * Clears the persisted Create Contract draft singleton and sessionStorage entry.
 * Safe to invoke from auth logout/user-switch handlers outside component setup.
 */
export function clearPersistedCreateContractDraft() {
  draft.active = false
  draft.docs   = []
  draft.role   = ''
  draft.ownerUserId = null
  draft.generatedDoc = null
  draft.targetContractId = undefined
  draft.targetContractDbId = undefined
  draft.returnPath = undefined
  draft.returnEditMode = false
  draft.amendmentMode = false
  draft.replacesDocumentId = null
  draft.replacesDocumentName = null
  draft.form = emptyForm()
  try {
    sessionStorage.removeItem(DRAFT_STORAGE_KEY)
  } catch {
    // Ignore storage errors
  }
}

export function useCreateContractDraft() {
  function saveDraft(form: DraftForm, docs: UploadedDoc[], role: Draft['role'], target?: SaveDraftTarget) {
    const clonedItems = form.equipmentItems && form.equipmentItems.length > 0
      ? form.equipmentItems.map(item => ({
          ...item,
          lockedFields: item.lockedFields ? [...item.lockedFields] : undefined,
        }))
      : [{
          productId: form.productId ?? null,
          itemCode: form.itemCode || '',
          description: form.description || '',
          serialNo: form.serialNo || '',
          sbuNumber: form.sbuNumber || '',
          equipmentName: form.equipmentName || '',
          brand: form.brand || '',
          model: form.model || '',
        }]
    draft.form = { ...form, equipmentItems: clonedItems }
    draft.docs   = [...docs]
    draft.role   = role
    if (target && 'ownerUserId' in target) {
      draft.ownerUserId = target.ownerUserId ?? null
    }
    draft.targetContractId = target?.targetContractId
    draft.targetContractDbId = target?.targetContractDbId
    draft.returnPath = target?.returnPath
    draft.returnEditMode = target?.returnEditMode ?? false
    draft.amendmentMode = target?.amendmentMode ?? false
    draft.replacesDocumentId = target?.replacesDocumentId ?? null
    draft.replacesDocumentName = target?.replacesDocumentName ?? null
    draft.active = true
    persistToSession()
  }

  function restoreDraft(expectedUserId?: number | string | null) {
    if (!draft.active) hydrateFromSession()
    if (!draft.active) return null
    if (
      expectedUserId !== undefined &&
      expectedUserId !== null &&
      draft.ownerUserId !== undefined &&
      draft.ownerUserId !== null &&
      String(draft.ownerUserId) !== String(expectedUserId)
    ) {
      clearPersistedCreateContractDraft()
      return null
    }
    const clonedItems: EquipmentItem[] = draft.form.equipmentItems && draft.form.equipmentItems.length > 0
      ? draft.form.equipmentItems.map((item, idx) => {
          const base: EquipmentItem = {
            ...item,
            productId: item.productId ?? (idx === 0 ? (draft.form.productId ?? null) : null),
            itemCode: item.itemCode || (idx === 0 ? (draft.form.itemCode || '') : ''),
            description: item.description || (idx === 0 ? (draft.form.description || '') : ''),
            serialNo: item.serialNo || (idx === 0 ? (draft.form.serialNo || '') : ''),
            sbuNumber: item.sbuNumber || (idx === 0 ? (draft.form.sbuNumber || '') : ''),
            equipmentName: item.equipmentName || (idx === 0 ? (draft.form.equipmentName || '') : ''),
            brand: item.brand || (idx === 0 ? (draft.form.brand || '') : ''),
            model: item.model || (idx === 0 ? (draft.form.model || '') : ''),
            lockedFields: item.lockedFields ? [...item.lockedFields] : undefined,
          }
          if (base.productId && !base.fromPrs) {
            base.fromPrs = true
          }
          if (base.fromPrs && (!base.lockedFields || base.lockedFields.length === 0)) {
            base.lockedFields = computeLockedFieldsForRow(base)
          }
          return base
        })
      : [{
          productId: draft.form.productId ?? null,
          itemCode: draft.form.itemCode || '',
          description: draft.form.description || '',
          serialNo: draft.form.serialNo || '',
          sbuNumber: draft.form.sbuNumber || '',
          equipmentName: draft.form.equipmentName || '',
          brand: draft.form.brand || '',
          model: draft.form.model || '',
          fromPrs: Boolean(draft.form.productId),
          lockedFields: draft.form.productId
            ? computeLockedFieldsForRow({
                itemCode: draft.form.itemCode || '',
                description: draft.form.description || '',
                serialNo: draft.form.serialNo || '',
                sbuNumber: draft.form.sbuNumber || '',
                equipmentName: draft.form.equipmentName || '',
                brand: draft.form.brand || '',
                model: draft.form.model || '',
              })
            : [],
        }]
    return { ...draft, form: { ...draft.form, equipmentItems: clonedItems }, docs: [...draft.docs] }
  }

  function setGeneratedDoc(doc: GeneratedDocument | null) {
    draft.generatedDoc = doc
    persistToSession()
  }

  function attachDoc(doc: UploadedDoc) {
    const existingIdx = draft.docs.findIndex(d => d.name === doc.name || (d.id && doc.id && d.id === doc.id))
    if (existingIdx !== -1) {
      draft.docs[existingIdx] = doc
    } else {
      draft.docs.push(doc)
    }
    draft.active = true
    persistToSession()
  }

  function clearDraft() {
    clearPersistedCreateContractDraft()
  }

  return { draft, saveDraft, restoreDraft, setGeneratedDoc, attachDoc, clearDraft }
}
