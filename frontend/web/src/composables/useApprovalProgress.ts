import { ref, onUnmounted } from 'vue'
import { useAuth } from './useAuth'
import type { TrackerStatus, WorkflowProgress } from '@/types/contractWorkflow'
import { mapProgressResponse } from '@/types/contractWorkflow'

/**
 * Live-data wiring for the Visual Contract Workflow Tracker (Phase 6).
 * Fetches contract-management's GET /contracts/{id}/approval-progress
 * and maps it onto the presentational WorkflowProgress shape.
 * `engine: false` (legacy single-manager flow, decision #9) maps to the
 * tracker's `empty` status. Aborts in-flight requests on unmount.
 */
export function useApprovalProgress() {
  const { state: authState } = useAuth()

  const workflow = ref<WorkflowProgress | null>(null)
  const status = ref<TrackerStatus>('loading')
  const error = ref<string | null>(null)
  const isEngine = ref(false)
  // Phase 7: role names owning the latest run's current step (top-level
  // `current_step_roles` from the progress response). Empty for legacy
  // contracts — the nudge button falls back to "Notify Manager".
  const currentStepRoles = ref<string[]>([])
  const myTasks = ref<{ id: number; role_name: string }[]>([])
  const escalatableTasks = ref<{ id: number; role_name: string; status: string; escalated_at: string | null; created_at: string | null }[]>([])
  let aborter: AbortController | null = null

  function apiBase(): string {
    return import.meta.env.VITE_CONTRACT_API_URL as string
  }

  async function fetchProgress(contractId: string | number, silent = false): Promise<void> {
    aborter?.abort()
    aborter = new AbortController()
    if (!silent || !workflow.value) {
      status.value = 'loading'
    }
    error.value = null

    try {
      const res = await fetch(`${apiBase()}/contracts/${contractId}/approval-progress`, {
        headers: {
          Accept: 'application/json',
          Authorization: `Bearer ${authState.token || ''}`,
        },
        signal: aborter.signal,
      })
      if (!res.ok) throw new Error('Failed to load approval progress.')
      const json = await res.json()
      const data = json.data ?? json
      myTasks.value = data.my_tasks ?? []

      const engineActive = Boolean(data.engine)
      const hasRuns = Array.isArray(data.runs) && data.runs.length > 0
      const hasExecution = Array.isArray(data.execution_stages) && data.execution_stages.length > 0

      if (!hasRuns && !hasExecution) {
        workflow.value = null
        status.value = 'empty'
        isEngine.value = false
        currentStepRoles.value = []
        escalatableTasks.value = []
        return
      }

      workflow.value = mapProgressResponse(String(contractId), data)
      status.value = 'ready'
      isEngine.value = engineActive
      currentStepRoles.value = engineActive && Array.isArray(data.current_step_roles) ? data.current_step_roles : []
      if (engineActive && Array.isArray(data.runs) && data.runs.length > 0) {
        const latestRun = data.runs[data.runs.length - 1]
        const fortyEightHoursMs = 48 * 60 * 60 * 1000
        const nowMs = Date.now()
        escalatableTasks.value = (latestRun.groups ?? [])
          .flatMap((g: any) => g.tasks ?? [])
          .filter((t: any) => {
            if (!t.is_current) return false
            if (t.status === 'on_hold') return true
            if (t.status === 'pending' && t.created_at) {
              const createdMs = new Date(t.created_at).getTime()
              return Number.isFinite(createdMs) && nowMs - createdMs >= fortyEightHoursMs
            }
            return false
          })
          .map((t: any) => ({
            id: t.id,
            role_name: t.role_name ?? `Role #${t.auth_role_id}`,
            status: t.status,
            escalated_at: t.escalated_at ?? null,
            created_at: t.created_at ?? null,
          }))
      } else {
        escalatableTasks.value = []
      }
    } catch (err) {
      if (err instanceof DOMException && err.name === 'AbortError') return
      error.value = err instanceof Error ? err.message : 'Failed to load approval progress.'
      status.value = 'error'
      isEngine.value = false
      currentStepRoles.value = []
      myTasks.value = []
      escalatableTasks.value = []
    }
  }

  function retry(contractId: string | number): void {
    void fetchProgress(contractId)
  }

  onUnmounted(() => aborter?.abort())

  async function decide(contractId: string, taskId: number, decision: 'approved' | 'rejected', comment?: string) {
    const response = await fetch(`${apiBase()}/contracts/${contractId}/approval-tasks/${taskId}/decision`, {
      method: 'POST',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', Authorization: `Bearer ${authState.token}` },
      body: JSON.stringify({ decision, comment }),
    })
    const result = await response.json()
    if (!response.ok) throw new Error(result.message ?? 'Approval decision could not be saved.')
  }

  return { workflow, status, error, isEngine, currentStepRoles, myTasks, escalatableTasks, fetchProgress, retry, decide }
}
