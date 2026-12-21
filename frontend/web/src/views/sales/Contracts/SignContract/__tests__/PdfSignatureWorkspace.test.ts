import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { defineComponent, nextTick, onMounted, watch } from 'vue'
import PdfSignatureWorkspace from '../PdfSignatureWorkspace.vue'

vi.mock('../../ContractDetail/signDraftPdf', () => ({
  SIGNATURE_MIN_WIDTH: 0.08,
  SIGNATURE_MAX_WIDTH: 0.35,
}))

vi.mock('@/lib/pdfViewer', () => ({
  default: defineComponent({
    name: 'VuePdfEmbedStub',
    props: {
      source: { type: String, required: true },
      page: { type: Number, required: true },
    },
    emits: ['loaded', 'rendered'],
    setup(props, { emit }) {
      onMounted(() => {
        emit('loaded', { numPages: 3 })
        emit('rendered')
      })
      watch(() => props.page, async () => {
        await nextTick()
        emit('rendered')
      })
    },
    template: '<div data-testid="pdf-stub">Page {{ page }}</div>',
  }),
}))

describe('PdfSignatureWorkspace multi-page signature placement', () => {
  it('keeps the signature overlay visible across page turns and places onto Page 2', async () => {
    const wrapper = mount(PdfSignatureWorkspace, {
      props: {
        pdfSource: 'blob:mock-pdf',
        signature: 'data:image/png;base64,mock',
        signatureWidth: 0.15,
        signerName: 'Alice Sales',
        includeNameBelowSignature: true,
        placement: { page: 1, x: 0.5, y: 0.6, width: 0.15 },
        disabled: false,
        attemptedSubmit: false,
      },
    })

    await flushPromises()
    await nextTick()

    // Signature overlay is visible on Page 1
    expect(wrapper.find('[data-testid="signature-overlay-box"]').exists()).toBe(true)

    // Turn to Page 2
    await wrapper.find('[data-testid="next-page-btn"]').trigger('click')
    await flushPromises()
    await nextTick()
    expect(wrapper.text()).toContain('Page 2 of 3')

    // Signature overlay MUST still travel to Page 2 so the user can move/place it here
    const overlayOnPage2 = wrapper.find('[data-testid="signature-overlay-box"]')
    expect(overlayOnPage2.exists()).toBe(true)
    expect(overlayOnPage2.text()).toContain('Click/drag to move to p.2')

    // Clicking Move-here button places the signature onto Page 2
    await wrapper.find('[data-testid="place-on-current-page-btn"]').trigger('click')
    const emitted = wrapper.emitted('update:placement')
    expect(emitted).toBeTruthy()
    expect(emitted![emitted!.length - 1]![0]).toMatchObject({ page: 2, width: 0.15 })
  })
})
