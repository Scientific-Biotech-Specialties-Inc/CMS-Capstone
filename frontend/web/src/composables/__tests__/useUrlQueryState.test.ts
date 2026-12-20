import { describe, expect, it, vi } from 'vitest'
import { nextTick, reactive } from 'vue'
import { useUrlNumberParam, useUrlStringParam } from '../useUrlQueryState'

const route = reactive<{ query: Record<string, string | undefined> }>({ query: {} })
const replace = vi.fn((arg: { query: Record<string, string | undefined> }) => {
  route.query = { ...arg.query }
  return Promise.resolve()
})

vi.mock('vue-router', () => ({
  useRoute: () => route,
  useRouter: () => ({ replace }),
}))

describe('useUrlQueryState', () => {
  it('syncs string and number params to route query and batches same-tick updates', async () => {
    route.query = { tab: 'backups', page: '3' }
    replace.mockClear()

    const tab = useUrlStringParam('tab', 'notifications', ['notifications', 'backups', 'playbook'] as const)
    const page = useUrlNumberParam('page', 1, 1)

    expect(tab.value).toBe('backups')
    expect(page.value).toBe(3)

    // Invalid values fall back to default
    route.query = { tab: 'invalid', page: '-2' }
    await nextTick()
    expect(tab.value).toBe('notifications')
    expect(page.value).toBe(1)

    // Same-tick updates coalesce into one router.replace call
    replace.mockClear()
    tab.value = 'playbook'
    page.value = 2
    await nextTick()
    await nextTick()
    expect(replace).toHaveBeenCalledTimes(1)
    expect(route.query).toEqual({ tab: 'playbook', page: '2' })

    // Returning to defaults strips params from URL
    tab.value = 'notifications'
    page.value = 1
    await nextTick()
    await nextTick()
    expect(route.query).toEqual({})
  })
})
