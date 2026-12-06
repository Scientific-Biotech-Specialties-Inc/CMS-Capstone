import { ref, computed } from 'vue'
import type { ApiRole, ApiPermission, Category } from '@/types/role'

const AUTH_API = (import.meta.env.VITE_AUTH_API_URL as string | undefined) ?? ''
const CONTRACT_API = (import.meta.env.VITE_CONTRACT_API_URL as string | undefined) ?? '/api/contract'
const BYPASS_CONFIRMATION = 'cms.contracts.bypass_submission_confirmation'

const AI_VIRTUAL_PERMISSIONS: ApiPermission[] = [
  { id: -1, name: 'AI Risk Assessment', slug: 'cms.ai.risk_assessment', system: 'cms' },
  { id: -2, name: 'AI Vendor Suggestions', slug: 'cms.ai.vendor_suggestions', system: 'cms' },
  { id: -3, name: 'OCR Autofill', slug: 'cms.ai.ocr', system: 'cms' },
  { id: -4, name: 'AI Contract Generator', slug: 'cms.ai.contract_generator', system: 'cms' },
]
const AI_SLUG_TO_ID: Record<string, number> = Object.fromEntries(
  AI_VIRTUAL_PERMISSIONS.map(permission => [permission.slug, permission.id])
)
const AI_ID_TO_SLUG: Record<number, string> = Object.fromEntries(
  AI_VIRTUAL_PERMISSIONS.map(permission => [permission.id, permission.slug])
)

// ── Slug → UI translation map ──────────────────────────────────────────
// Maps each DB permission slug to the frontend category key and pill label.
// Add new slugs here when new CMS permissions are seeded.
const SLUG_UI_MAP: Record<string, { category: string; label: string }> = {
  // Contracts
  'cms.contracts.view':    { category: 'contracts', label: 'View' },
  'cms.contracts.create':  { category: 'contracts', label: 'Create' },
  'cms.contracts.edit':    { category: 'contracts', label: 'Edit' },
  'cms.contracts.delete':  { category: 'contracts', label: 'Delete' },
  'cms.contracts.approve': { category: 'contracts', label: 'Approve' },
  [BYPASS_CONFIRMATION]: { category: 'contracts', label: 'Bypass Submission Confirmation' },

  // Business Partners & Suppliers
  'cms.partners.view':   { category: 'partners', label: 'View' },
  'cms.partners.create': { category: 'partners', label: 'Create' },
  'cms.partners.edit':   { category: 'partners', label: 'Edit' },
  'cms.partners.delete': { category: 'partners', label: 'Delete' },

  // AI Features
  'cms.ai.risk_assessment':    { category: 'ai_features', label: 'AI Risk Assessment' },
  'cms.ai.vendor_suggestions': { category: 'ai_features', label: 'AI Vendor Suggestions' },
  'cms.ai.ocr':                { category: 'ai_features', label: 'OCR Autofill' },
  'cms.ai.contract_generator': { category: 'ai_features', label: 'AI Contract Generator' },
}

// The fixed UI category structure (labels stay exactly as designed)
export const UI_CATEGORIES: Category[] = [
  {
    key: 'contracts',
    label: 'Contracts',
    permissions: [
      { key: 'cms.contracts.view',    label: 'View' },
      { key: 'cms.contracts.create',  label: 'Create' },
      { key: 'cms.contracts.edit',    label: 'Edit' },
      { key: 'cms.contracts.delete',  label: 'Delete' },
      { key: 'cms.contracts.approve', label: 'Approve' },
      { key: BYPASS_CONFIRMATION, label: 'Bypass Submission Confirmation' },
    ],
  },
  {
    key: 'partners',
    label: 'Business Partners & Suppliers',
    permissions: [
      { key: 'cms.partners.view',   label: 'View' },
      { key: 'cms.partners.create', label: 'Create' },
      { key: 'cms.partners.edit',   label: 'Edit' },
      { key: 'cms.partners.delete', label: 'Delete' },
    ],
  },
  {
    key: 'ai_features',
    label: 'AI Features',
    permissions: [
      { key: 'cms.ai.risk_assessment',    label: 'AI Risk Assessment' },
      { key: 'cms.ai.vendor_suggestions', label: 'AI Vendor Suggestions' },
      { key: 'cms.ai.ocr',                label: 'OCR Autofill' },
      { key: 'cms.ai.contract_generator', label: 'AI Contract Generator' },
    ],
  },
]

// ── Helpers ───────────────────────────────────────────────────────────
function authHeaders(): HeadersInit {
  const token = localStorage.getItem('access_token')
  const sessionId = localStorage.getItem('session_id')
  return {
    'Accept': 'application/json',
    'Content-Type': 'application/json',
    ...(token ? { 'Authorization': `Bearer ${token}` } : {}),
    ...(sessionId ? { 'X-Session-ID': sessionId } : {}),
  }
}

async function fetchJson<T>(baseUrl: string, path: string, options?: RequestInit): Promise<T> {
  const res = await fetch(`${baseUrl}${path}`, {
    ...options,
    headers: { ...authHeaders(), ...options?.headers },
  })
  if (res.status === 401) {
    localStorage.removeItem('user')
    localStorage.removeItem('session_id')
    localStorage.removeItem('access_token')
    localStorage.removeItem('cms_ai_permissions')
    const returnUrl = encodeURIComponent(window.location.href)
    window.location.href = `/?redirect_uri=${returnUrl}&error=session_expired`
    throw new Error('Session expired. Redirecting to login...')
  }
  if (!res.ok) {
    const body = await res.json().catch(() => ({}))
    throw new Error(body?.message ?? `HTTP ${res.status}`)
  }
  return res.json() as Promise<T>
}

function apiFetch<T>(path: string, options?: RequestInit): Promise<T> {
  return fetchJson<T>(AUTH_API, path, options)
}

function contractApiFetch<T>(path: string, options?: RequestInit): Promise<T> {
  return fetchJson<T>(CONTRACT_API, path, options)
}

// ── Composable ────────────────────────────────────────────────────────
export function useRolePermissions() {
  const roles           = ref<ApiRole[]>([])
  const allPermissions  = ref<ApiPermission[]>([])
  // rolePermissionIds[roleId] = Set of permission IDs currently assigned
  const rolePermissionIds      = ref<Record<number, Set<number>>>({})
  const savedRolePermissionIds = ref<Record<number, Set<number>>>({})
  const aiRoleSlugs            = ref<Record<string, string[]>>({})
  const isLoading              = ref(false)
  const error                  = ref<string | null>(null)

  function setsEqual(a?: Set<number>, b?: Set<number>): boolean {
    if (!a && !b) return true
    if (!a || !b || a.size !== b.size) return false
    for (const id of a) {
      if (!b.has(id)) return false
    }
    return true
  }

  const dirtyRoleIds = computed<Set<number>>(() => {
    const dirty = new Set<number>()
    for (const role of roles.value) {
      if (!setsEqual(rolePermissionIds.value[role.id], savedRolePermissionIds.value[role.id])) {
        dirty.add(role.id)
      }
    }
    return dirty
  })

  /** Convert a DB permission slug to its UI category key (for SLUG_UI_MAP members) */
  function slugToCategory(slug: string): string | null {
    return SLUG_UI_MAP[slug]?.category ?? null
  }

  /** Load roles list */
  async function fetchRoles() {
    const data = await apiFetch<any>('/admin/roles')
    roles.value = Array.isArray(data) ? data : (data.data || [])
  }

  /** Load all available permissions */
  async function fetchAllPermissions() {
    type PermissionPage = ApiPermission[] | { data: ApiPermission[]; last_page?: number }
    const data = await apiFetch<PermissionPage>('/admin/permissions?per_page=100')
    const permissionsArray = Array.isArray(data) ? data : data.data
    if (!permissionsArray.some(permission => permission.slug === BYPASS_CONFIRMATION)) {
      const search = await apiFetch<PermissionPage>(`/admin/permissions?search=${BYPASS_CONFIRMATION}`)
      const bypass = (Array.isArray(search) ? search : search.data).find(permission => permission.slug === BYPASS_CONFIRMATION)
      if (bypass) permissionsArray.push(bypass)
    }
    // Only keep CMS CRUD permissions that appear in the UI map
    const dbPerms = permissionsArray.filter((p: ApiPermission) => SLUG_UI_MAP[p.slug] !== undefined)

    allPermissions.value = [...dbPerms, ...AI_VIRTUAL_PERMISSIONS]
  }

  /** Load server-persisted AI feature permissions grouped by role name */
  async function fetchAllAiRolePermissions() {
    const res = await contractApiFetch<{ data?: Record<string, string[]> }>('/roles/ai-permissions')
    aiRoleSlugs.value = res?.data ?? {}
  }

  /** Load permissions already assigned to a single role */
  async function fetchRolePermissions(roleId: number) {
    const ids = await apiFetch<number[]>(`/admin/roles/${roleId}/permissions`)
    // Filter to only include IDs that exist in allPermissions (which contains only cms slugs)
    const allowedIds = new Set(allPermissions.value.map(p => p.id))
    const validIds = ids.filter(id => allowedIds.has(id))

    const set = new Set(validIds)

    const roleName = roles.value.find(r => r.id === roleId)?.name
    if (roleName) {
      const slugs = aiRoleSlugs.value[roleName] ?? []
      for (const slug of slugs) {
        const virtualId = AI_SLUG_TO_ID[slug]
        if (virtualId !== undefined) {
          set.add(virtualId)
        }
      }
    }

    rolePermissionIds.value = {
      ...rolePermissionIds.value,
      [roleId]: new Set(set),
    }
    savedRolePermissionIds.value = {
      ...savedRolePermissionIds.value,
      [roleId]: new Set(set),
    }
  }

  /** Initialise: load everything in parallel */
  async function init() {
    isLoading.value = true
    error.value = null
    try {
      await Promise.all([fetchRoles(), fetchAllPermissions(), fetchAllAiRolePermissions()])
      await Promise.all(roles.value.map(r => fetchRolePermissions(r.id)))
    } catch (e: any) {
      error.value = e.message ?? 'Failed to load permissions'
    } finally {
      isLoading.value = false
    }
  }

  /** Toggle a single permission for a role (local, optimistic) */
  function togglePermission(roleId: number, permId: number) {
    const set = rolePermissionIds.value[roleId] ??= new Set()
    set.has(permId) ? set.delete(permId) : set.add(permId)
    // Replace the inner Set AND the top-level object so all computed
    // properties (enabledCounts, activePermSlugs) re-evaluate.
    rolePermissionIds.value = {
      ...rolePermissionIds.value,
      [roleId]: new Set(set),
    }
  }

  /** Toggle an entire category for a role (local, optimistic) */
  function toggleCategory(roleId: number, categoryKey: string, allOn: boolean) {
    const categoryPerms = allPermissions.value.filter(
      p => SLUG_UI_MAP[p.slug]?.category === categoryKey
    )
    const set = new Set(rolePermissionIds.value[roleId] ?? [])
    for (const p of categoryPerms) {
      allOn ? set.delete(p.id) : set.add(p.id)
    }
    // Replace both the inner Set and the top-level object for full reactivity
    rolePermissionIds.value = {
      ...rolePermissionIds.value,
      [roleId]: set,
    }
  }

  /** Persist current state for a role to auth-service and contract-management */
  async function saveRolePermissions(roleId: number): Promise<void> {
    const permIds = [...(rolePermissionIds.value[roleId] ?? new Set())]

    const backendIds = permIds.filter(id => id > 0)
    const aiSlugs = permIds
      .filter(id => id < 0)
      .map(id => AI_ID_TO_SLUG[id])
      .filter((slug): slug is string => Boolean(slug))

    const roleName = roles.value.find(r => r.id === roleId)?.name

    const [, aiRes] = await Promise.all([
      apiFetch(`/admin/roles/${roleId}/permissions`, {
        method: 'POST',
        body: JSON.stringify({ permissions: backendIds }),
      }),
      roleName
        ? contractApiFetch<{ data?: { permissions?: string[] } }>(
            `/roles/${encodeURIComponent(roleName)}/ai-permissions`,
            {
              method: 'PUT',
              body: JSON.stringify({ permissions: aiSlugs }),
            }
          )
        : Promise.resolve(null),
    ])

    if (roleName && aiRes?.data?.permissions) {
      aiRoleSlugs.value = {
        ...aiRoleSlugs.value,
        [roleName]: aiRes.data.permissions,
      }
    }

    // Re-sync from server so pill state and count badge always match reality
    await fetchRolePermissions(roleId)
  }

  /** Persist all roles that have unsaved permission edits */
  async function saveDirtyRoles(): Promise<number[]> {
    const ids = [...dirtyRoleIds.value]
    if (ids.length === 0) return []
    const results = await Promise.allSettled(ids.map(id => saveRolePermissions(id).then(() => id)))
    const saved: number[] = []
    let firstError: unknown = null
    for (const result of results) {
      if (result.status === 'fulfilled') {
        saved.push(result.value)
      } else if (!firstError) {
        firstError = result.reason
      }
    }
    if (firstError) throw firstError
    return saved
  }

  /** Get the active permission IDs for a role as an array (for prop passing) */
  function getActivePermIds(roleId: number): number[] {
    return [...(rolePermissionIds.value[roleId] ?? new Set())]
  }

  /** Look up a DB permission ID by its slug */
  function permIdBySlug(slug: string): number | undefined {
    return allPermissions.value.find(p => p.slug === slug)?.id
  }

  return {
    roles,
    allPermissions,
    rolePermissionIds,
    dirtyRoleIds,
    isLoading,
    error,
    UI_CATEGORIES,
    init,
    fetchRoles,
    fetchAllPermissions,
    fetchRolePermissions,
    togglePermission,
    toggleCategory,
    saveRolePermissions,
    saveDirtyRoles,
    getActivePermIds,
    permIdBySlug,
    slugToCategory,
  }
}
