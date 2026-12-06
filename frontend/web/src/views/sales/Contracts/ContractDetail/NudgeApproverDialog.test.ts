import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import NudgeApproverDialog from './NudgeApproverDialog.vue'

describe('NudgeApproverDialog', () => {
  it('submits trimmed remark note when reminding approver', async () => {
    const wrapper = mount(NudgeApproverDialog, {
      props: {
        open: true,
        nudgeLabel: 'Nudge Manager',
        targetRoles: ['Manager'],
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

    expect(wrapper.text()).toContain('Manager')
    await wrapper.find('#nudge-remark').setValue('  Client needs approval today  ')
    await wrapper.find('form').trigger('submit')

    expect(wrapper.emitted('confirm')).toEqual([['Client needs approval today']])
    wrapper.unmount()
  })
})
