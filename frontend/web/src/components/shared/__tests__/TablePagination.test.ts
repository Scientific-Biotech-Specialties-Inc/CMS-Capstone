import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import TablePagination from '../TablePagination.vue'

function getPageButtonLabels(wrapper: ReturnType<typeof mount>): string[] {
  const buttons = wrapper.findAll('button')
  // First button is Previous, last button is Next
  return buttons.slice(1, -1).map(b => b.text().trim())
}

describe('TablePagination', () => {
  it('shows only page 1 when only 1 page of items exists', () => {
    const wrapper = mount(TablePagination, {
      props: { currentPage: 1, totalItems: 4, itemsPerPage: 10 },
    })

    expect(getPageButtonLabels(wrapper)).toEqual(['1'])
    const buttons = wrapper.findAll('button')
    expect(buttons[0].attributes('disabled')).toBeDefined()
    expect(buttons[buttons.length - 1].attributes('disabled')).toBeDefined()
  })

  it('shows only pages 1 and 2 when 2 pages exist', () => {
    const wrapper = mount(TablePagination, {
      props: { currentPage: 1, totalItems: 15, itemsPerPage: 10 },
    })

    expect(getPageButtonLabels(wrapper)).toEqual(['1', '2'])
  })

  it('shows only pages 1, 2, 3 when 3 pages exist', () => {
    const wrapper = mount(TablePagination, {
      props: { currentPage: 2, totalItems: 25, itemsPerPage: 10 },
    })

    expect(getPageButtonLabels(wrapper)).toEqual(['1', '2', '3'])
  })

  it('renders a 5-page sliding window anchored at the end when on the last page of 8', () => {
    const wrapper = mount(TablePagination, {
      props: { currentPage: 8, totalItems: 80, itemsPerPage: 10 },
    })

    expect(getPageButtonLabels(wrapper)).toEqual(['4', '5', '6', '7', '8'])
  })

  it('emits update:currentPage when clicking an available page', async () => {
    const wrapper = mount(TablePagination, {
      props: { currentPage: 1, totalItems: 30, itemsPerPage: 10 },
    })

    const pageButtons = wrapper.findAll('button').slice(1, -1)
    await pageButtons[2].trigger('click')
    expect(wrapper.emitted('update:currentPage')).toEqual([[3]])
  })
})
