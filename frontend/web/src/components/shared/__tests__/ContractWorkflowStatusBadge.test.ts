import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ContractWorkflowStatusBadge from '../ContractWorkflowStatusBadge.vue'

describe('ContractWorkflowStatusBadge', () => {
  it('renders execution workflowStatus when present', () => {
    const wrapper = mount(ContractWorkflowStatusBadge, {
      props: { workflowStatus: 'SBSI Review', approvalStatus: 'Approved', hasCategoryWorkflow: true },
    })
    expect(wrapper.text()).toBe('SBSI Review')
  })

  it('renders In Approval when Pending with an active approval workflow instance', () => {
    const wrapper = mount(ContractWorkflowStatusBadge, {
      props: {
        workflowStatus: null,
        approvalStatus: 'Pending',
        hasPendingApprovalWorkflow: true,
        hasCategoryWorkflow: true,
      },
    })
    expect(wrapper.text()).toBe('In Approval')
  })

  it('renders No Workflow only when Pending and the contract type has no active workflow', () => {
    const wrapper = mount(ContractWorkflowStatusBadge, {
      props: {
        workflowStatus: null,
        approvalStatus: 'Pending',
        hasPendingApprovalWorkflow: false,
        hasCategoryWorkflow: false,
      },
    })
    expect(wrapper.text()).toBe('No Workflow')
  })

  it('renders nothing when Pending under an active-workflow category without an instance', () => {
    const wrapper = mount(ContractWorkflowStatusBadge, {
      props: {
        workflowStatus: null,
        approvalStatus: 'Pending',
        hasPendingApprovalWorkflow: false,
        hasCategoryWorkflow: true,
      },
    })
    expect(wrapper.text()).toBe('')
  })
})
