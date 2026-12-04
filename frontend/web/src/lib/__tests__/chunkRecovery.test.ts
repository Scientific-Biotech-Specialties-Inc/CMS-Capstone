import { beforeEach, describe, expect, it, vi } from 'vitest'
import { attemptChunkRecovery, isChunkLoadError } from '../chunkRecovery'

describe('chunkRecovery', () => {
  beforeEach(() => {
    sessionStorage.clear()
  })

  it('recognizes stale module and CSS preload errors across browsers', () => {
    expect(isChunkLoadError(new TypeError('Failed to fetch dynamically imported module: https://sbsi.tech/cms/assets/DocumentViewer-DPjzPR6N.js'))).toBe(true)
    expect(isChunkLoadError(new Error('Unable to preload CSS for /cms/assets/DocumentViewer-ZmWoN1a7.css'))).toBe(true)
    expect(isChunkLoadError(new Error('Importing a module script failed.'))).toBe(true)
    expect(isChunkLoadError(new Error('Network Error'))).toBe(false)
  })

  it('reloads once cleanly on stale chunk error and prevents rapid reload loops', () => {
    const navigate = vi.fn()
    const target = 'https://sbsi.tech/cms/sales/contracts/CTR-C6OALZ/documents/1'

    expect(attemptChunkRecovery(target, navigate, 1_000)).toBe(true)
    expect(navigate).toHaveBeenCalledTimes(1)
    expect(navigate).toHaveBeenCalledWith(target)

    // Same target within 15s cooldown refuses to loop
    expect(attemptChunkRecovery(target, navigate, 5_000)).toBe(false)
    expect(navigate).toHaveBeenCalledTimes(1)

    // After cooldown expires, recovery is allowed again
    expect(attemptChunkRecovery(target, navigate, 20_000)).toBe(true)
    expect(navigate).toHaveBeenCalledTimes(2)
  })
})
