import { mount } from '@vue/test-utils'
import { beforeEach, describe, expect, it, vi } from 'vitest'
import WorkflowEditWarningDialog from './WorkflowEditWarningDialog.vue'
import type { ContractTypeWithWorkflow } from '@/types/workflow'

const { verifyWorkflowEditPassword } = vi.hoisted(() => ({
  verifyWorkflowEditPassword: vi.fn(),
}))

vi.mock('@/composables/useWorkflowBuilder', () => ({
  useWorkflowBuilder: () => ({ verifyWorkflowEditPassword }),
}))

const contractType: ContractTypeWithWorkflow = {
  contract_type_id: 7,
  contract_type_name: 'Service Agreement',
  is_active: true,
  total_contracts_count: 3,
  in_progress_contracts_count: 2,
  active_workflow: null,
  draft_workflow: null,
}

describe('WorkflowEditWarningDialog', () => {
  beforeEach(() => {
    verifyWorkflowEditPassword.mockReset()
  })

  it('warns about existing contracts, asks for password on Yes, and emits verified token', async () => {
    verifyWorkflowEditPassword.mockResolvedValue('tok-verified-7')

    const wrapper = mount(WorkflowEditWarningDialog, {
      props: { open: true, contractType },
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

    expect(wrapper.text()).toContain('Existing Contracts Detected')
    expect(wrapper.text()).toContain('Total existing contracts')
    expect(wrapper.text()).toContain('3')
    expect(wrapper.text()).toContain('Ongoing contracts')
    expect(wrapper.text()).toContain('2')

    const proceedBtn = wrapper.findAll('button').find(b => b.text().includes('Yes, Proceed'))
    await proceedBtn?.trigger('click')

    const pwdInput = wrapper.find('#wf-edit-password')
    expect(pwdInput.exists()).toBe(true)
    await pwdInput.setValue('MySecret123!')
    await wrapper.find('form').trigger('submit')
    await Promise.resolve()

    expect(verifyWorkflowEditPassword).toHaveBeenCalledWith(7, 'MySecret123!')
    expect(wrapper.emitted('verified')).toEqual([['tok-verified-7']])
    wrapper.unmount()
  })
})
