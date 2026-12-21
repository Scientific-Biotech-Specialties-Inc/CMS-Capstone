import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { stageRequiresDocument, nextExecutionStage } from '@/composables/useContractExecution'
import { isContractSignedLocked } from '@/types/contract'
import ExecutionReviewHeader from '../ExecutionReviewHeader.vue'
import ReturnSubmissionDialog from '../ReturnSubmissionDialog.vue'
import ContractDetailHeader from '../../ContractDetail/ContractDetailHeader.vue'

vi.mock('@/components/shared/DocumentIntegrityBadge.vue', () => ({
  default: { template: '<div data-testid="integrity-badge" />' },
}))

describe('Execution document review & amendment lock helpers', () => {
  it('only marks For Signing and Signed as document-requiring execution stages', () => {
    expect(stageRequiresDocument('For Signing')).toBe(true)
    expect(stageRequiresDocument('Signed')).toBe(true)
    expect(stageRequiresDocument('SBSI Review')).toBe(false)
    expect(stageRequiresDocument('Client Review')).toBe(false)
    expect(stageRequiresDocument('Notarized PDF')).toBe(false)
    expect(stageRequiresDocument(null)).toBe(false)

    expect(nextExecutionStage('For Signing')).toBe('Signed')
    expect(nextExecutionStage('Signed')).toBe('Notarized PDF')
  })

  it('detects signed contracts for full amendment locking', () => {
    expect(isContractSignedLocked({ workflowStatus: 'Signed', docs: [] })).toBe(true)
    expect(isContractSignedLocked({ workflowStatus: 'Notarized PDF', docs: [] })).toBe(true)
    expect(isContractSignedLocked({ workflowStatus: 'For Signing', signedDocumentId: 'doc-1', docs: [] })).toBe(true)
    expect(isContractSignedLocked({ workflowStatus: 'For Signing', docs: [{ id: '1', name: 's.pdf', size: 10, type: 'pdf', category: 'signed' }] })).toBe(true)
    expect(isContractSignedLocked({ workflowStatus: 'For Signing', docs: [{ id: '1', name: 'd.pdf', size: 10, type: 'pdf', category: 'draft' }] })).toBe(false)
    expect(isContractSignedLocked({ workflowStatus: 'SBSI Review', docs: [] })).toBe(false)
  })
})

describe('ExecutionReviewHeader', () => {
  it('renders Confirm Submission and Return Submission buttons on the upper right and emits events', async () => {
    const wrapper = mount(ExecutionReviewHeader, {
      props: {
        contractTitle: 'Medix Philippines',
        contractCode: 'CTR-101',
        stage: 'For Signing',
        submittedBy: 'Alice Sales',
        submittedAt: '2026-12-07T02:00:00Z',
        documents: [
          {
            id: 'signed-1',
            name: 'signed-contract.pdf',
            badge: 'Signed Version',
            badgeClass: 'bg-blue-50 text-brand-navy border-blue-200',
            subtext: 'Submitted by Alice Sales',
          },
        ],
        activeDocId: 'signed-1',
        canConfirm: true,
        submitting: false,
      },
    })

    const confirmBtn = wrapper.find('[data-testid="confirm-submission-btn"]')
    const returnBtn = wrapper.find('[data-testid="return-submission-btn"]')
    expect(confirmBtn.exists()).toBe(true)
    expect(confirmBtn.text()).toContain('Confirm Submission')
    expect(returnBtn.exists()).toBe(true)

    await confirmBtn.trigger('click')
    expect(wrapper.emitted('confirm')).toHaveLength(1)

    await returnBtn.trigger('click')
    expect(wrapper.emitted('return')).toHaveLength(1)
  })
})

describe('ReturnSubmissionDialog', () => {
  it('requires a reason first and then prompts "Are you sure?" before emitting confirm', async () => {
    const wrapper = mount(ReturnSubmissionDialog, {
      props: {
        open: true,
        stageLabel: 'Signed PDF',
        loading: false,
      },
      global: {
        stubs: {
          Dialog: { template: '<div><slot /></div>' },
          DialogContent: { template: '<div><slot /></div>' },
          DialogHeader: { template: '<div><slot /></div>' },
          DialogTitle: { template: '<h2><slot /></h2>' },
          DialogDescription: { template: '<p><slot /></p>' },
        },
      },
    })

    const continueBtn = wrapper.findAll('button').find(b => b.text().trim() === 'Continue')
    await continueBtn!.trigger('click')
    expect(wrapper.text()).toContain('Please provide a reason')
    expect(wrapper.emitted('confirm')).toBeUndefined()

    await wrapper.find('textarea').setValue('Signature missing on page 3')
    await continueBtn!.trigger('click')

    expect(wrapper.text()).toContain('Are you sure?')
    const finalBtn = wrapper.find('[data-testid="final-return-submission-btn"]')
    await finalBtn.trigger('click')
    expect(wrapper.emitted('confirm')?.[0]).toEqual(['Signature missing on page 3'])
  })
})

describe('ContractDetailHeader - Create Amendment locked when signed', () => {
  it('disables and prevents clicking Create Amendment when amendmentLocked is true', async () => {
    const wrapper = mount(ContractDetailHeader, {
      props: {
        contract: {
          id: 'CTR-99',
          businessPartner: 'Medix Philippines',
          category: 'Service Agreement',
          itemCode: 'ITM-0101',
          description: 'Desc',
          serialNo: 'SN-2026-0101',
          region: 'Luzon',
          startDate: '2026-01-01',
          endDate: '2027-01-01',
          approvalStatus: 'Approved',
          workflowStatus: 'Signed',
          contractLink: '',
          createdBy: 'Alice',
          docs: [],
        },
        days: 120,
        isEditing: false,
        amendmentLocked: true,
      },
    })

    const amendBtn = wrapper.findAll('button').find(b => b.text().includes('Create Amendment'))
    expect(amendBtn).toBeDefined()
    expect(amendBtn!.attributes('disabled')).toBeDefined()

    await amendBtn!.trigger('click')
    expect(wrapper.emitted('edit')).toBeUndefined()
  })
})
