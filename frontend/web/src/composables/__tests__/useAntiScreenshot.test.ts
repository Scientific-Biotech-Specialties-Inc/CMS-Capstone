import { defineComponent, h } from 'vue'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { useAntiScreenshot } from '../useAntiScreenshot'

function mountHarness(onBlockedAttempt = vi.fn()) {
  let api!: ReturnType<typeof useAntiScreenshot>
  const Harness = defineComponent({
    setup() {
      api = useAntiScreenshot({ onBlockedAttempt })
      return () => h('div', { onContextmenu: api.handleContextMenu }, api.isShieldActive.value ? 'HIDDEN' : 'VISIBLE')
    },
  })
  const wrapper = mount(Harness)
  return { wrapper, api, onBlockedAttempt }
}

describe('useAntiScreenshot', () => {
  afterEach(() => {
    vi.restoreAllMocks()
  })

  it('activates the privacy shield on PrintScreen keyup and notifies', async () => {
    const { wrapper, api, onBlockedAttempt } = mountHarness()

    expect(api.isShieldActive.value).toBe(false)
    window.dispatchEvent(new KeyboardEvent('keyup', { key: 'PrintScreen', code: 'PrintScreen', cancelable: true }))
    await wrapper.vm.$nextTick()

    expect(api.isShieldActive.value).toBe(true)
    expect(api.shieldReason.value).toBe('shortcut')
    expect(onBlockedAttempt).toHaveBeenCalledWith('shortcut')

    // Remains active on window focus until explicitly dismissed
    window.dispatchEvent(new Event('focus'))
    expect(api.isShieldActive.value).toBe(true)

    api.dismissShield()
    expect(api.isShieldActive.value).toBe(false)
    wrapper.unmount()
  })

  it('blocks Ctrl+P print shortcut and activates the privacy shield', () => {
    const { wrapper, api, onBlockedAttempt } = mountHarness()

    const event = new KeyboardEvent('keydown', { key: 'p', ctrlKey: true, cancelable: true })
    window.dispatchEvent(event)

    expect(event.defaultPrevented).toBe(true)
    expect(api.isShieldActive.value).toBe(true)
    expect(api.shieldReason.value).toBe('shortcut')
    expect(onBlockedAttempt).toHaveBeenCalledWith('shortcut')
    wrapper.unmount()
  })

  it('hides workspace on window blur (e.g. Snipping Tool) and restores automatically on focus', () => {
    const { wrapper, api } = mountHarness()

    window.dispatchEvent(new Event('blur'))
    expect(api.isShieldActive.value).toBe(true)
    expect(api.shieldReason.value).toBe('blur')

    window.dispatchEvent(new Event('focus'))
    expect(api.isShieldActive.value).toBe(false)
    expect(api.shieldReason.value).toBeNull()
    wrapper.unmount()
  })

  it('prevents right-click context menu and invokes blocked attempt callback', async () => {
    const { wrapper, onBlockedAttempt } = mountHarness()

    const evt = new MouseEvent('contextmenu', { cancelable: true })
    wrapper.element.dispatchEvent(evt)

    expect(evt.defaultPrevented).toBe(true)
    expect(onBlockedAttempt).toHaveBeenCalledWith('contextmenu')
    wrapper.unmount()
  })

  it('cleans up window listeners on unmount', () => {
    const { wrapper, api } = mountHarness()
    wrapper.unmount()

    window.dispatchEvent(new Event('blur'))
    expect(api.isShieldActive.value).toBe(false)
  })
})
