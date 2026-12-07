import { ref } from 'vue'
import { useAuth } from './useAuth'
import type {
  PlaybookClause,
  PlaybookClauseAuditEntry,
  PlaybookClauseSavePayload,
} from '@/types/playbook'

export function usePlaybookClauses() {
  const { state } = useAuth()

  const clauses = ref<PlaybookClause[]>([])
  const history = ref<PlaybookClauseAuditEntry[]>([])
  const loading = ref(false)
  const loadingHistory = ref(false)
  const saving = ref(false)
  const error = ref<string | null>(null)

  function apiBase(): string {
    return (import.meta.env.VITE_AI_API_URL as string | undefined) ?? '/api/ai'
  }

  function authHeaders(): HeadersInit {
    const sessionId = localStorage.getItem('session_id')
    return {
      Accept: 'application/json',
      'Content-Type': 'application/json',
      ...(state.token ? { Authorization: `Bearer ${state.token}` } : {}),
      ...(sessionId ? { 'X-Session-ID': sessionId } : {}),
    }
  }

  async function fetchClauses(): Promise<PlaybookClause[]> {
    loading.value = true
    error.value = null
    try {
      const res = await fetch(`${apiBase()}/playbook-clauses`, {
        headers: authHeaders(),
        credentials: 'same-origin',
      })
      const json = await res.json().catch(() => ({}))
      if (!res.ok) throw new Error(json.message || 'Failed to load playbook clauses.')
      clauses.value = json.data ?? []
      return clauses.value
    } catch (err) {
      error.value = err instanceof Error ? err.message : 'Failed to load playbook clauses.'
      return []
    } finally {
      loading.value = false
    }
  }

  async function fetchHistory(clauseId: number): Promise<PlaybookClauseAuditEntry[]> {
    loadingHistory.value = true
    try {
      const res = await fetch(`${apiBase()}/playbook-clauses/${clauseId}/history`, {
        headers: authHeaders(),
        credentials: 'same-origin',
      })
      const json = await res.json().catch(() => ({}))
      if (!res.ok) throw new Error(json.message || 'Failed to load clause audit history.')
      history.value = json.data ?? []
      return history.value
    } finally {
      loadingHistory.value = false
    }
  }

  async function createClause(payload: PlaybookClauseSavePayload): Promise<PlaybookClause> {
    saving.value = true
    try {
      const res = await fetch(`${apiBase()}/playbook-clauses`, {
        method: 'POST',
        headers: authHeaders(),
        credentials: 'same-origin',
        body: JSON.stringify(payload),
      })
      const json = await res.json().catch(() => ({}))
      if (!res.ok) {
        const messages = json.errors
          ? Object.values(json.errors as Record<string, string[]>).flat()
          : [json.message || 'Failed to create playbook clause.']
        throw new Error(messages.join(' '))
      }
      await fetchClauses()
      return json.data as PlaybookClause
    } finally {
      saving.value = false
    }
  }

  async function updateClause(clauseId: number, payload: PlaybookClauseSavePayload): Promise<PlaybookClause> {
    saving.value = true
    try {
      const res = await fetch(`${apiBase()}/playbook-clauses/${clauseId}`, {
        method: 'PUT',
        headers: authHeaders(),
        credentials: 'same-origin',
        body: JSON.stringify(payload),
      })
      const json = await res.json().catch(() => ({}))
      if (!res.ok) {
        const messages = json.errors
          ? Object.values(json.errors as Record<string, string[]>).flat()
          : [json.message || 'Failed to update playbook clause.']
        throw new Error(messages.join(' '))
      }
      await fetchClauses()
      return json.data as PlaybookClause
    } finally {
      saving.value = false
    }
  }

  return {
    clauses,
    history,
    loading,
    loadingHistory,
    saving,
    error,
    fetchClauses,
    fetchHistory,
    createClause,
    updateClause,
  }
}
