import { ref } from 'vue'
import { useAuth } from './useAuth'
import type {
  CoverageUser,
  ProxyDelegationPayload,
  RoleFallbackRule,
  StuckApprovalTask,
} from '@/types/workflow'

export function useApprovalCoverage() {
  const { state: authState } = useAuth()

  const stuckTasks = ref<StuckApprovalTask[]>([])
  const fallbacks = ref<RoleFallbackRule[]>([])
  const users = ref<CoverageUser[]>([])
  const loadingStuck = ref(false)
  const loadingFallbacks = ref(false)
  const saving = ref(false)
  const error = ref<string | null>(null)

  function apiBase(): string {
    return (import.meta.env.VITE_CONTRACT_API_URL as string | undefined) ?? '/api/contract'
  }

  function authHeaders(): HeadersInit {
    const sessionId = localStorage.getItem('session_id')
    return {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      ...(authState.token ? { Authorization: `Bearer ${authState.token}` } : {}),
      ...(sessionId ? { 'X-Session-ID': sessionId } : {}),
    }
  }

  async function fetchStuckTasks(staleHours = 48): Promise<StuckApprovalTask[]> {
    loadingStuck.value = true
    error.value = null
    try {
      const res = await fetch(`${apiBase()}/workflows/coverage/stuck-tasks?stale_hours=${staleHours}`, {
        headers: authHeaders(),
        credentials: 'same-origin',
      })
      const json = await res.json().catch(() => ({}))
      if (!res.ok) throw new Error(json.message || 'Failed to load stuck approval tasks.')
      stuckTasks.value = json.data ?? []
      return stuckTasks.value
    } catch (err) {
      error.value = err instanceof Error ? err.message : 'Failed to load stuck approval tasks.'
      return []
    } finally {
      loadingStuck.value = false
    }
  }

  async function fetchUsers(): Promise<CoverageUser[]> {
    try {
      const res = await fetch(`${apiBase()}/workflows/coverage/users`, {
        headers: authHeaders(),
        credentials: 'same-origin',
      })
      if (!res.ok) return []
      const json = await res.json()
      users.value = json.data ?? []
      return users.value
    } catch {
      return []
    }
  }

  async function fetchFallbacks(): Promise<RoleFallbackRule[]> {
    loadingFallbacks.value = true
    error.value = null
    try {
      const res = await fetch(`${apiBase()}/workflows/coverage/fallbacks`, {
        headers: authHeaders(),
        credentials: 'same-origin',
      })
      const json = await res.json().catch(() => ({}))
      if (!res.ok) throw new Error(json.message || 'Failed to load role fallback rules.')
      fallbacks.value = json.data ?? []
      return fallbacks.value
    } catch (err) {
      error.value = err instanceof Error ? err.message : 'Failed to load role fallback rules.'
      return []
    } finally {
      loadingFallbacks.value = false
    }
  }

  async function saveFallback(
    authRoleId: number,
    payload: {
      role_name_snapshot?: string
      fallback_role_id?: number | null
      fallback_role_name?: string | null
      fallback_user_id?: number | null
      fallback_user_name?: string | null
      is_active?: boolean
      reason: string
    },
  ): Promise<RoleFallbackRule> {
    saving.value = true
    try {
      const res = await fetch(`${apiBase()}/workflows/coverage/fallbacks/${authRoleId}`, {
        method: 'PUT',
        headers: authHeaders(),
        credentials: 'same-origin',
        body: JSON.stringify(payload),
      })
      const json = await res.json().catch(() => ({}))
      if (!res.ok) throw new Error(json.message || 'Failed to save fallback rule.')
      await fetchFallbacks()
      return json.data as RoleFallbackRule
    } finally {
      saving.value = false
    }
  }

  async function deleteFallback(authRoleId: number, reason: string): Promise<void> {
    saving.value = true
    try {
      const res = await fetch(`${apiBase()}/workflows/coverage/fallbacks/${authRoleId}`, {
        method: 'DELETE',
        headers: authHeaders(),
        credentials: 'same-origin',
        body: JSON.stringify({ reason }),
      })
      const json = await res.json().catch(() => ({}))
      if (!res.ok) throw new Error(json.message || 'Failed to remove fallback rule.')
      await fetchFallbacks()
    } finally {
      saving.value = false
    }
  }

  async function reassignTask(contractId: string, taskId: number, userId: number, reason: string): Promise<void> {
    saving.value = true
    try {
      const res = await fetch(`${apiBase()}/contracts/${contractId}/approval-tasks/${taskId}/reassign`, {
        method: 'POST',
        headers: authHeaders(),
        credentials: 'same-origin',
        body: JSON.stringify({ user_id: userId, reason }),
      })
      const json = await res.json().catch(() => ({}))
      if (!res.ok) throw new Error(json.message || 'Failed to reassign task.')
    } finally {
      saving.value = false
    }
  }

  async function overrideTask(
    contractId: string,
    taskId: number,
    decision: 'approved' | 'rejected',
    reason: string,
  ): Promise<void> {
    saving.value = true
    try {
      const res = await fetch(`${apiBase()}/contracts/${contractId}/approval-tasks/${taskId}/override`, {
        method: 'POST',
        headers: authHeaders(),
        credentials: 'same-origin',
        body: JSON.stringify({ decision, reason }),
      })
      const json = await res.json().catch(() => ({}))
      if (!res.ok) throw new Error(json.message || 'Failed to override task.')
    } finally {
      saving.value = false
    }
  }

  async function escalateTask(contractId: string, taskId: number, reason: string): Promise<void> {
    saving.value = true
    try {
      const res = await fetch(`${apiBase()}/contracts/${contractId}/approval-tasks/${taskId}/escalate`, {
        method: 'POST',
        headers: authHeaders(),
        credentials: 'same-origin',
        body: JSON.stringify({ reason }),
      })
      const json = await res.json().catch(() => ({}))
      if (!res.ok) throw new Error(json.message || 'Failed to escalate task.')
    } finally {
      saving.value = false
    }
  }

  async function createProxyDelegation(payload: ProxyDelegationPayload): Promise<void> {
    saving.value = true
    try {
      const res = await fetch(`${apiBase()}/workflows/coverage/proxy-delegation`, {
        method: 'POST',
        headers: authHeaders(),
        credentials: 'same-origin',
        body: JSON.stringify(payload),
      })
      const json = await res.json().catch(() => ({}))
      if (!res.ok) throw new Error(json.message || 'Failed to create proxy delegation.')
    } finally {
      saving.value = false
    }
  }

  return {
    stuckTasks,
    fallbacks,
    users,
    loadingStuck,
    loadingFallbacks,
    saving,
    error,
    fetchStuckTasks,
    fetchUsers,
    fetchFallbacks,
    saveFallback,
    deleteFallback,
    reassignTask,
    overrideTask,
    escalateTask,
    createProxyDelegation,
  }
}
