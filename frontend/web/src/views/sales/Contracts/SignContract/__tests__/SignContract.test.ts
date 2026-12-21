import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import { useAuth } from '@/composables/useAuth'
import SignerDetailsPanel from '../SignerDetailsPanel.vue'
import ExecutionActionDialog from '../../ContractDetail/ExecutionActionDialog.vue'

vi.mock('vue-router', () => ({
  useRouter: () => ({
    push: vi.fn(),
    resolve: (path: string) => ({ href: `/cms${path}` }),
  }),
  useRoute: () => ({ path: '/sales/contracts/CTR-101' }),
}))

describe('SignerDetailsPanel', () => {
  it('renders required field asterisk indicators', () => {
    const wrapper = mount(SignerDetailsPanel, {
      props: {
        signerName: '',
        signature: null,
        signatureWidth: 0.20,
        consent: false,
        hasPlacement: false,
        submitting: false,
        disabled: false,
        attemptedSubmit: false,
        error: '',
      },
    })

    expect(wrapper.text()).toContain('Full Legal Name *')
    expect(wrapper.text()).toContain('Signature *')
    expect(wrapper.text()).toContain('Placement Required *')
    expect(wrapper.text()).toContain('I confirm my intent to sign this approved draft at the position shown. *')
  })

  it('displays inline validation errors when attemptedSubmit is true and fields are missing', () => {
    const wrapper = mount(SignerDetailsPanel, {
      props: {
        signerName: '',
        signature: null,
        signatureWidth: 0.20,
        consent: false,
        hasPlacement: false,
        submitting: false,
        disabled: false,
        attemptedSubmit: true,
        error: '',
      },
    })

    expect(wrapper.text()).toContain('Full name is required.')
    expect(wrapper.text()).toContain('Please draw or upload a signature.')
    expect(wrapper.text()).toContain('Consent confirmation is required.')
  })

  it('allows selecting signature size presets', async () => {
    const wrapper = mount(SignerDetailsPanel, {
      props: {
        signerName: 'Jane Doe',
        signature: 'data:image/png;base64,mock',
        signatureWidth: 0.20,
        consent: true,
        hasPlacement: true,
        submitting: false,
        disabled: false,
        attemptedSubmit: false,
        error: '',
      },
    })

    const buttons = wrapper.findAll('button')
    const compactBtn = buttons.find(b => b.text().includes('Compact'))
    expect(compactBtn).toBeDefined()

    await compactBtn!.trigger('click')
    expect(wrapper.emitted('update:signatureWidth')?.[0]).toEqual([0.10])
  })

  it('displays the authenticated user full name in the locked input field', () => {
    const wrapper = mount(SignerDetailsPanel, {
      props: {
        signerName: 'Maria Clara Santos',
        signerEmail: 'maria@sbsi.test',
        signerRole: 'Sales',
        signature: null,
        signatureWidth: 0.20,
        consent: false,
        hasPlacement: false,
        submitting: false,
        disabled: false,
        attemptedSubmit: false,
        error: '',
      },
    })

    const nameInput = wrapper.find('input[type="text"]')
    expect((nameInput.element as HTMLInputElement).value).toBe('Maria Clara Santos')
    expect(nameInput.attributes('disabled')).toBeDefined()
    expect(nameInput.attributes('readonly')).toBeDefined()
  })

  it('provides an optional "Add name below signature?" toggle switch and emits updated boolean', async () => {
    const wrapper = mount(SignerDetailsPanel, {
      props: {
        signerName: 'Maria Clara Santos',
        signature: 'data:image/png;base64,mock',
        signatureWidth: 0.10,
        includeNameBelowSignature: false,
        consent: false,
        hasPlacement: false,
        submitting: false,
        disabled: false,
        attemptedSubmit: false,
        error: '',
      },
    })

    expect(wrapper.text()).toContain('Add name below signature?')
    const toggle = wrapper.find('[data-testid="toggle-name-below-signature"]')
    expect(toggle.exists()).toBe(true)
    expect(toggle.attributes('aria-checked')).toBe('false')

    await toggle.trigger('click')
    expect(wrapper.emitted('update:includeNameBelowSignature')?.[0]).toEqual([true])
  })

  it('allows switching to Upload Signed PDF mode directly inside the full-page panel', async () => {
    const wrapper = mount(SignerDetailsPanel, {
      props: {
        signerName: 'Maria Clara Santos',
        signature: null,
        signatureWidth: 0.20,
        signingMethod: 'e_signature',
        consent: false,
        hasPlacement: false,
        submitting: false,
        disabled: false,
        attemptedSubmit: false,
        error: '',
      },
    })

    const uploadTab = wrapper.findAll('button[role="tab"]').find(b => b.text().includes('Upload Signed PDF'))
    expect(uploadTab).toBeDefined()
    await uploadTab!.trigger('click')
    expect(wrapper.emitted('update:signingMethod')?.[0]).toEqual(['scanned_upload'])
  })
})

describe('useAuth fullName resolution', () => {
  const { state, fullName } = useAuth()
  const originalUser = state.user

  afterEach(() => {
    state.user = originalUser
  })

  it('builds First Middle Last from nested profile fields', () => {
    state.user = {
      id: 1,
      email: 'maria@sbsi.test',
      first_name: '',
      last_name: '',
      role: 'Sales',
      permissions: [],
      profile: {
        first_name: 'Maria',
        middle_name: 'Clara',
        last_name: 'Santos',
      },
    }
    expect(fullName.value).toBe('Maria Clara Santos')
  })

  it('builds First Last from top-level fields when middle_name is absent', () => {
    state.user = {
      id: 2,
      email: 'juan@sbsi.test',
      first_name: 'Juan',
      last_name: 'Dela Cruz',
      role: 'Manager',
      permissions: [],
    }
    expect(fullName.value).toBe('Juan Dela Cruz')
  })

  it('returns empty string when profile name fields are missing (does not fall back to email)', () => {
    state.user = {
      id: 3,
      email: 'noname@sbsi.test',
      first_name: '',
      last_name: '',
      role: 'Sales',
      permissions: [],
    }
    expect(fullName.value).toBe('')
  })
})

describe('ExecutionActionDialog - Sign in the Application flow', () => {
  it('displays Continue to Sign in the Application button and required asterisks', () => {
    const wrapper = mount(ExecutionActionDialog, {
      props: {
        contractId: 'CTR-101',
        action: 'submit',
        execution: {
          enabled: true,
          stage: 'For Signing',
          paused: false,
          awaiting_confirmation: false,
          draft_document_id: 'doc-123',
          pending: null,
          history: [],
          allowed: {
            submit: true,
            confirm: false,
            pause: true,
            resume: false,
            revise: false,
            auto_confirm: true,
          },
        },
        save: vi.fn(),
        loadDraft: vi.fn(),
        draftUrl: '',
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

    expect(wrapper.text()).toContain('Signing Method *')
    expect(wrapper.text()).toContain('Sign in the Application')
    expect(wrapper.text()).toContain('Signed PDF Document *')
    expect(wrapper.text()).not.toContain('Full Viewer')
  })
})

describe('ExecutionActionDialog - Review Document Full Viewer card', () => {
  const dialogStubs = {
    Dialog: { template: '<div><slot /></div>' },
    DialogContent: { template: '<div><slot /></div>' },
    DialogHeader: { template: '<div><slot /></div>' },
    DialogTitle: { template: '<h2><slot /></h2>' },
    DialogDescription: { template: '<p><slot /></p>' },
  }

  const baseExecution = {
    enabled: true,
    stage: 'For Signing' as const,
    paused: false,
    awaiting_confirmation: true,
    draft_document_id: 'draft-1',
    pending: {
      id: 42,
      action: 'submit' as const,
      stage: 'For Signing' as const,
      state: 'pending' as const,
      document_id: 'signed-doc-99',
      draft_document_id: 'draft-1',
      document_name: 'Signed_Contract.pdf',
      document_size: 204800,
      document_category: 'signed',
      created_at: '2026-12-06T08:00:00Z',
      submitted_by_name: 'Alice Sales',
      reason: null,
    },
    history: [],
    allowed: {
      submit: false,
      confirm: true,
      pause: false,
      resume: false,
      revise: false,
      auto_confirm: false,
    },
  }

  it.each(['confirm', 'return'] as const)(
    'shows Full Viewer links for both Signed Version and Unsigned Version without inline preview for %s action',
    (action) => {
      const wrapper = mount(ExecutionActionDialog, {
        props: {
          contractId: 'CTR-101',
          action,
          execution: baseExecution,
          save: vi.fn(),
          loadDraft: vi.fn(),
          draftUrl: '',
        },
        global: { stubs: dialogStubs },
      })

      const fullViewerLinks = wrapper.findAll('a[target="_blank"]')
      expect(fullViewerLinks).toHaveLength(2)
      expect(fullViewerLinks[0]?.text()).toContain('Full Viewer')
      expect(fullViewerLinks[0]?.attributes('href')).toBe('/cms/sales/contracts/CTR-101/documents/signed-doc-99')
      expect(fullViewerLinks[0]?.attributes('rel')).toBe('noopener')
      expect(fullViewerLinks[1]?.text()).toContain('Full Viewer')
      expect(fullViewerLinks[1]?.attributes('href')).toBe('/cms/sales/contracts/CTR-101/documents/draft-1')
      expect(fullViewerLinks[1]?.attributes('rel')).toBe('noopener')
      expect(wrapper.text()).toContain('Signed_Contract.pdf')
      expect(wrapper.text()).toContain('Signed Version')
      expect(wrapper.text()).toContain('Unsigned Contract Draft')
      expect(wrapper.text()).toContain('Unsigned Version')
      expect(wrapper.text()).not.toContain('Preview Here')
      expect(wrapper.find('iframe').exists()).toBe(false)
    }
  )

  it('shows only Unsigned Version when no signed document is attached yet', () => {
    const wrapper = mount(ExecutionActionDialog, {
      props: {
        contractId: 'CTR-101',
        action: 'confirm',
        execution: {
          ...baseExecution,
          stage: 'SBSI Review',
          pending: {
            ...baseExecution.pending,
            stage: 'SBSI Review',
            document_id: null,
            document_name: null,
            document_category: null,
          },
        },
        save: vi.fn(),
        loadDraft: vi.fn(),
        draftUrl: '',
      },
      global: { stubs: dialogStubs },
    })

    const fullViewerLinks = wrapper.findAll('a[target="_blank"]')
    expect(fullViewerLinks).toHaveLength(1)
    expect(fullViewerLinks[0]?.attributes('href')).toBe('/cms/sales/contracts/CTR-101/documents/draft-1')
    expect(wrapper.text()).toContain('Unsigned Version')
    expect(wrapper.text()).not.toContain('Signed Version')
  })
})

