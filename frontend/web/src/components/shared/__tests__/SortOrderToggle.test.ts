import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import SortOrderToggle from '../SortOrderToggle.vue'

describe('SortOrderToggle', () => {
  it('highlights Newest (Desc) by default and emits asc when toggled', async () => {
    const wrapper = mount(SortOrderToggle, {
      props: { modelValue: 'desc' },
    })

    const descBtn = wrapper.find('[data-testid="sort-desc-btn"]')
    const ascBtn = wrapper.find('[data-testid="sort-asc-btn"]')

    expect(descBtn.classes()).toContain('bg-brand-navy')
    expect(ascBtn.classes()).not.toContain('bg-brand-navy')

    await ascBtn.trigger('click')
    expect(wrapper.emitted('update:modelValue')).toEqual([['asc']])
  })
})
