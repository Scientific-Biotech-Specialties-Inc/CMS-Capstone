import { reactive } from 'vue'
import type { ContractRegion, UploadedDoc } from '@/types/contract'

export interface AmendmentDraftForm {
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

interface AmendmentDraftState {
  active:     boolean
  contractId: string
  form:       AmendmentDraftForm
  newDocs:    UploadedDoc[]
}

const emptyForm = (): AmendmentDraftForm => ({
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

// Module-level singleton so navigating CreateAmendment -> DocumentViewer -> ContractEditor -> CreateAmendment
// preserves all in-progress amendment form edits and newly uploaded/edited documents.
const state = reactive<AmendmentDraftState>({
  active:     false,
  contractId: '',
  form:       emptyForm(),
  newDocs:    [],
})

export function useAmendmentDraft() {
  function saveAmendmentDraft(contractId: string, form: AmendmentDraftForm, newDocs: UploadedDoc[]) {
    state.active = true
    state.contractId = contractId
    state.form = { ...form }
    state.newDocs = [...newDocs]
  }

  function restoreAmendmentDraft(contractId: string) {
    if (!state.active || state.contractId !== contractId) return null
    return {
      form: { ...state.form },
      newDocs: [...state.newDocs],
    }
  }

  function attachAmendmentDoc(contractId: string, doc: UploadedDoc) {
    if (!state.active || state.contractId !== contractId) {
      state.active = true
      state.contractId = contractId
    }
    const existingIdx = state.newDocs.findIndex(d =>
      (doc.id && d.id === doc.id) ||
      (doc.replacesDocumentId && d.replacesDocumentId === doc.replacesDocumentId),
    )
    if (existingIdx !== -1) {
      state.newDocs[existingIdx] = doc
    } else {
      state.newDocs.push(doc)
    }
  }

  function clearAmendmentDraft() {
    state.active = false
    state.contractId = ''
    state.form = emptyForm()
    state.newDocs = []
  }

  return {
    amendmentDraft: state,
    saveAmendmentDraft,
    restoreAmendmentDraft,
    attachAmendmentDoc,
    clearAmendmentDraft,
  }
}
