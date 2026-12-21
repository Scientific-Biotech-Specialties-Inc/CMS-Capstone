import { beforeEach, describe, expect, it, vi } from 'vitest'
import {
  clearPersistedCreateContractDraft,
  emptyCreateContractForm,
  useCreateContractDraft,
} from '../useCreateContractDraft'
import { useAuth } from '../useAuth'

describe('useCreateContractDraft', () => {
  beforeEach(() => {
    sessionStorage.clear()
    localStorage.clear()
    clearPersistedCreateContractDraft()
    vi.restoreAllMocks()
  })

  it('persists and restores draft scoped to ownerUserId', () => {
    const { saveDraft, restoreDraft } = useCreateContractDraft()
    const form = {
      ...emptyCreateContractForm(),
      businessPartner: 'Davao Doctors Hospital',
      category: 'Equipment Lease',
      noMonetaryValue: true,
      productId: 42,
      prsInstitutionId: 7,
      prsBranchId: 3,
    }

    saveDraft(form, [], 'sales', { ownerUserId: 101 })

    const raw = sessionStorage.getItem('cms_create_contract_draft_v1')
    expect(raw).toBeTruthy()
    expect(JSON.parse(raw!).ownerUserId).toBe(101)

    const restored = restoreDraft(101)
    expect(restored).not.toBeNull()
    expect(restored?.form.businessPartner).toBe('Davao Doctors Hospital')
    expect(restored?.form.noMonetaryValue).toBe(true)
    expect(restored?.form.productId).toBe(42)
  })

  it('discards and clears draft when restored by a different user', () => {
    const { saveDraft, restoreDraft, draft } = useCreateContractDraft()
    saveDraft(
      { ...emptyCreateContractForm(), businessPartner: 'Private Partner' },
      [],
      'sales',
      { ownerUserId: 101 },
    )

    const restored = restoreDraft(202)
    expect(restored).toBeNull()
    expect(draft.active).toBe(false)
    expect(draft.form.businessPartner).toBe('')
    expect(sessionStorage.getItem('cms_create_contract_draft_v1')).toBeNull()
  })

  it('clears all draft and PRS fields on clearDraft()', () => {
    const { saveDraft, clearDraft, draft } = useCreateContractDraft()
    saveDraft(
      {
        ...emptyCreateContractForm(),
        businessPartner: 'Acme',
        contractValue: '250000',
        productId: 99,
        prsInstitutionId: 5,
        prsBranchId: 2,
      },
      [],
      'admin',
      { ownerUserId: 1 },
    )

    clearDraft()

    expect(draft.active).toBe(false)
    expect(draft.ownerUserId).toBeNull()
    expect(draft.form.businessPartner).toBe('')
    expect(draft.form.contractValue).toBe('')
    expect(draft.form.productId).toBeUndefined()
    expect(draft.form.prsInstitutionId).toBeUndefined()
    expect(draft.form.prsBranchId).toBeUndefined()
    expect(sessionStorage.getItem('cms_create_contract_draft_v1')).toBeNull()
  })

  it('clears draft on logout()', async () => {
    const { saveDraft, draft } = useCreateContractDraft()
    saveDraft(
      { ...emptyCreateContractForm(), businessPartner: 'Stale Partner' },
      [],
      'manager',
      { ownerUserId: 55 },
    )

    vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce({ ok: true } as Response)
    const originalLocation = window.location
    Object.defineProperty(window, 'location', {
      configurable: true,
      value: { href: '/cms/manager/contracts/create' },
    })

    try {
      await useAuth().logout()
    } finally {
      Object.defineProperty(window, 'location', { configurable: true, value: originalLocation })
    }

    expect(draft.active).toBe(false)
    expect(draft.form.businessPartner).toBe('')
    expect(sessionStorage.getItem('cms_create_contract_draft_v1')).toBeNull()
  })

  it('clears stale amendment draft metadata and sessionStorage via clearDraft()', () => {
    const { saveDraft, clearDraft, draft } = useCreateContractDraft()
    saveDraft(
      { ...emptyCreateContractForm(), businessPartner: 'Davao Doctors Hospital' },
      [],
      'sales',
      {
        targetContractId: 'CTR-FPP3IV',
        returnPath: '/sales/contracts/CTR-FPP3IV/amend',
        returnEditMode: false,
        amendmentMode: true,
      },
    )

    expect(draft.active).toBe(true)
    expect(draft.amendmentMode).toBe(true)
    expect(draft.returnEditMode).toBe(false)

    clearDraft()

    expect(draft.active).toBe(false)
    expect(draft.amendmentMode).toBe(false)
    expect(draft.targetContractId).toBeUndefined()
    expect(sessionStorage.getItem('cms_create_contract_draft_v1')).toBeNull()
  })
})
