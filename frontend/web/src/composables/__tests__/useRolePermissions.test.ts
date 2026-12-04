import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useRolePermissions } from '../useRolePermissions'

const ROLES = [
  { id: 1, name: 'Manager', description: 'Manager role' },
  { id: 2, name: 'Sales', description: 'Sales role' },
]

const PERMISSIONS = [
  { id: 10, name: 'View Contracts', slug: 'cms.contracts.view', system: 'cms' },
  { id: 11, name: 'Create Contracts', slug: 'cms.contracts.create', system: 'cms' },
  { id: 12, name: 'Approve Contracts', slug: 'cms.contracts.approve', system: 'cms' },
]

function jsonResponse(body: unknown, ok = true, status = 200) {
  return {
    ok,
    status,
    json: async () => body,
  } as Response
}

describe('useRolePermissions multi-role dirty tracking & bulk save', () => {
  let serverPerms: Record<number, number[]>
  let serverAiPerms: Record<string, string[]>
  let failRoleIds: Set<number>

  beforeEach(() => {
    localStorage.clear()
    serverPerms = { 1: [10, 12], 2: [10] }
    serverAiPerms = {
      Sales: ['cms.ai.ocr', 'cms.ai.contract_generator'],
    }
    failRoleIds = new Set()

    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL, init?: RequestInit) => {
      const url = String(input)
      if (url.endsWith('/admin/roles')) return jsonResponse(ROLES)
      if (url.includes('/admin/permissions')) return jsonResponse(PERMISSIONS)

      if (url.endsWith('/roles/ai-permissions') && (!init?.method || init.method === 'GET')) {
        return jsonResponse({ data: serverAiPerms })
      }

      const aiMatch = url.match(/\/roles\/([^/]+)\/ai-permissions$/)
      if (aiMatch && init?.method === 'PUT') {
        const roleName = decodeURIComponent(aiMatch[1])
        const payload = JSON.parse(String(init.body)) as { permissions: string[] }
        serverAiPerms[roleName] = payload.permissions
        return jsonResponse({ data: { role_name: roleName, permissions: payload.permissions } })
      }

      const match = url.match(/\/admin\/roles\/(\d+)\/permissions$/)
      if (match) {
        const roleId = Number(match[1])
        if (init?.method === 'POST') {
          if (failRoleIds.has(roleId)) {
            return jsonResponse({ message: `Failed saving role ${roleId}` }, false, 500)
          }
          const payload = JSON.parse(String(init.body)) as { permissions: number[] }
          serverPerms[roleId] = payload.permissions
          return jsonResponse({ ok: true })
        }
        return jsonResponse(serverPerms[roleId] ?? [])
      }

      return jsonResponse({}, false, 404)
    }))
  })

  it('tracks dirty roles across switches, clears on toggle-back, and saves all edited roles', async () => {
    const store = useRolePermissions()
    await store.init()

    expect(store.dirtyRoleIds.value.size).toBe(0)

    store.togglePermission(1, 11)
    store.togglePermission(2, 11)
    expect([...store.dirtyRoleIds.value]).toEqual([1, 2])

    // Toggling back role 1 removes its Editing state
    store.togglePermission(1, 11)
    expect([...store.dirtyRoleIds.value]).toEqual([2])

    // Edit role 1 again and save both roles at once
    store.togglePermission(1, 11)
    const saved = await store.saveDirtyRoles()

    expect(saved.sort()).toEqual([1, 2])
    expect(store.dirtyRoleIds.value.size).toBe(0)
    expect(serverPerms[1]).toEqual([10, 12, 11])
    expect(serverPerms[2]).toEqual([10, 11])
  })

  it('keeps only the failed role dirty when a bulk save partially fails', async () => {
    const store = useRolePermissions()
    await store.init()

    store.togglePermission(1, 11)
    store.togglePermission(2, 11)
    failRoleIds.add(2)

    await expect(store.saveDirtyRoles()).rejects.toThrow('Failed saving role 2')

    expect([...store.dirtyRoleIds.value]).toEqual([2])
    expect(serverPerms[1]).toEqual([10, 12, 11])
    expect(serverPerms[2]).toEqual([10])
  })

  it('loads and persists AI feature permissions via backend API rather than localStorage', async () => {
    const firstSession = useRolePermissions()
    await firstSession.init()

    // Manager starts with no AI permissions; Sales has seeded defaults
    const generatorId = firstSession.permIdBySlug('cms.ai.contract_generator')!
    expect(firstSession.getActivePermIds(1)).not.toContain(generatorId)
    expect(firstSession.getActivePermIds(2)).toContain(generatorId)

    // First admin grants AI Contract Generator to Manager and saves
    firstSession.togglePermission(1, generatorId)
    expect([...firstSession.dirtyRoleIds.value]).toEqual([1])
    await firstSession.saveDirtyRoles()

    expect(firstSession.dirtyRoleIds.value.size).toBe(0)
    expect(serverAiPerms.Manager).toEqual(['cms.ai.contract_generator'])
    expect(localStorage.getItem('cms_frontend_perms_Manager')).toBeNull()

    // Second admin session on a clean browser sees the exact same DB-backed state
    const secondSession = useRolePermissions()
    await secondSession.init()
    expect(secondSession.getActivePermIds(1)).toContain(generatorId)
  })
})
