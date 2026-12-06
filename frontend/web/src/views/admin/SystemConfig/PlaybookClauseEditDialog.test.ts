import { mount } from '@vue/test-utils'
import { describe, expect, it } from 'vitest'
import PlaybookClauseEditDialog from './PlaybookClauseEditDialog.vue'
import type { PlaybookClause } from '@/types/playbook'

const clause: PlaybookClause = {
  id: 1,
  clause_code: 'PAY-01',
  title: 'Standard Payment Terms',
  category: 'Payment Terms',
  standard_text: 'Payment is due within 30 days of invoice date.',
  is_active: true,
}

describe('PlaybookClauseEditDialog', () => {
  it('requires remark before moving to password step and emits save payload with password', async () => {
    const wrapper = mount(PlaybookClauseEditDialog, {
      props: { open: true, clause },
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

    await wrapper.find('#pb-text').setValue('Payment is due within 45 days of invoice date.')
    await wrapper.find('#pb-remark').setValue('Updated window to Net 45')
    await wrapper.find('form').trigger('submit')

    const pwd = wrapper.find('#pb-password')
    expect(pwd.exists()).toBe(true)
    await pwd.setValue('AdminPass123!')
    await wrapper.find('form').trigger('submit')

    expect(wrapper.emitted('save')).toEqual([[
      {
        clause_code: undefined,
        category: 'Payment Terms',
        title: 'Standard Payment Terms',
        standard_text: 'Payment is due within 45 days of invoice date.',
        is_active: true,
        remark: 'Updated window to Net 45',
        password: 'AdminPass123!',
      },
    ]])
    wrapper.unmount()
  })
})
