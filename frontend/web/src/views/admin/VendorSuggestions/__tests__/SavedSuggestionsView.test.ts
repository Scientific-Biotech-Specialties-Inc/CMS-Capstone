import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import SavedSuggestionsView from '../SavedSuggestionsView.vue'

const pushMock = vi.fn()

vi.mock('vue-router', () => ({
  useRoute: () => ({ path: '/admin/vendor-suggestions/saved' }),
  useRouter: () => ({ push: pushMock }),
}))

vi.mock('@/composables/useAuth', () => ({
  useAuth: () => ({ role: { value: 'Admin' } }),
}))

vi.mock('@/components/ui/button', () => ({
  Button: {
    template: '<button type="button"><slot /></button>',
  },
}))

describe('SavedSuggestionsView', () => {
  beforeEach(() => {
    pushMock.mockReset()
    sessionStorage.clear()
  })

  it('renders saved vendor details strictly read-only with no editable form inputs', () => {
    sessionStorage.setItem('cms_saved_vendor_suggestions', JSON.stringify([
      {
        candidateId: 10,
        vendorId: 99,
        vendorType: 'supplier',
        name: 'Biotech Reagents PH Corp.',
        industry: 'Clinical Diagnostics',
        region: 'Luzon',
        contactPerson: 'Maria Santos',
        email: 'sales@biotechph.com',
        phone: '09171234567',
        address: 'Makati City, Metro Manila',
        tinNumber: '123-456-789-000',
        savedAt: '2026-12-19T11:00:00.000Z',
      },
    ]))

    const wrapper = mount(SavedSuggestionsView)

    expect(wrapper.text()).toContain('Biotech Reagents PH Corp.')
    expect(wrapper.text()).toContain('Clinical Diagnostics')
    expect(wrapper.text()).toContain('123-456-789-000')
    expect(wrapper.text()).toContain('View Only')
    expect(wrapper.findAll('input, select, textarea')).toHaveLength(0)
  })

  it('shows empty state fallback when no saved vendors exist in session storage', () => {
    const wrapper = mount(SavedSuggestionsView)

    expect(wrapper.text()).toContain('No recently saved vendor found')
    expect(wrapper.findAll('input, select, textarea')).toHaveLength(0)
  })
})
