import { afterEach, describe, expect, it, vi } from 'vitest'
import { __testing, emitDomainSync, onDomainSync, useRealtimeSync } from '../useRealtimeSync'

describe('useRealtimeSync', () => {
  afterEach(() => {
    __testing.clearListeners()
  })

  it('dispatches domain_sync events to matching subscribers and tracks sync counters', () => {
    const contractHandler = vi.fn()
    const vendorHandler = vi.fn()

    onDomainSync(['contracts', 'execution'], contractHandler, { debounceMs: 0 })
    onDomainSync(['vendors'], vendorHandler, { debounceMs: 0 })

    emitDomainSync({ resource: 'contracts', action: 'created', contract_id: 42 })

    expect(contractHandler).toHaveBeenCalledTimes(1)
    expect(contractHandler.mock.calls[0][0].contractId).toBe(42)
    expect(vendorHandler).not.toHaveBeenCalled()

    const { syncCounters } = useRealtimeSync()
    expect(syncCounters.value.contracts).toBeGreaterThanOrEqual(1)
  })

  it('scopes handlers by contractId and stops invoking after unsubscribe', () => {
    const handler = vi.fn()
    const unsub = onDomainSync(['approvals'], handler, { debounceMs: 0, contractId: 100 })

    emitDomainSync({ resource: 'approvals', action: 'decided', contract_id: 200 })
    expect(handler).not.toHaveBeenCalled()

    emitDomainSync({ resource: 'approvals', action: 'decided', contract_id: 100 })
    expect(handler).toHaveBeenCalledTimes(1)

    unsub()
    emitDomainSync({ resource: 'approvals', action: 'decided', contract_id: 100 })
    expect(handler).toHaveBeenCalledTimes(1)
  })
})
