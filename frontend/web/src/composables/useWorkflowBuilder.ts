import { ref } from 'vue'
import { useAuth } from './useAuth'
import type {
  AffectedWorkflowContract,
  AssignableRole,
  ContractTypeWithWorkflow,
  Workflow,
  WorkflowSaveMeta,
  WorkflowSavePayload,
} from '@/types/workflow'

// Stored in memory only so normal dialog -> editor navigation works seamlessly,
// while any browser refresh clears the token and re-prompts the warning/password modal.
const editAuthTokens = new Map<number, string>()

/**
 * Admin / Super Admin Workflow Builder data layer (Phase 4). Talks to
 * contract-management's /workflows/* endpoints, including password gate,
 * contract restarts, and contract type deletion with audit remarks.
 */
export function useWorkflowBuilder() {
  const { state: authState } = useAuth()

  const loading = ref(false)
  const error = ref<string | null>(null)
  const contractTypes = ref<ContractTypeWithWorkflow[]>([])
  const lastSaveMeta = ref<WorkflowSaveMeta | null>(null)

  function authHeaders(): HeadersInit {
    const sessionId = localStorage.getItem('session_id')
    return {
      'Accept': 'application/json',
      'Content-Type': 'application/json',
      'Authorization': `Bearer ${authState.token || ''}`,
      ...(sessionId ? { 'X-Session-ID': sessionId } : {}),
    }
  }

  function apiBase(): string {
    return import.meta.env.VITE_CONTRACT_API_URL as string
  }

  async function fetchContractTypesWithWorkflows(): Promise<ContractTypeWithWorkflow[]> {
    loading.value = true
    error.value = null
    try {
      const res = await fetch(`${apiBase()}/workflows/contract-types`, { headers: authHeaders() })
      if (!res.ok) throw new Error('Failed to load contract types.')
      const json = await res.json()
      contractTypes.value = json.data || []
      return contractTypes.value
    } catch (err) {
      error.value = err instanceof Error ? err.message : 'Failed to load contract types.'
      return []
    } finally {
      loading.value = false
    }
  }

  async function createContractType(categoryName: string): Promise<ContractTypeWithWorkflow> {
    const res = await fetch(`${apiBase()}/workflows/contract-types`, {
      method: 'POST',
      headers: authHeaders(),
      body: JSON.stringify({ category_name: categoryName }),
    })

    const json = await res.json().catch(() => ({}))
    if (!res.ok) {
      const messages = json.errors
        ? Object.values(json.errors as Record<string, string[]>).flat()
        : [json.message || 'Failed to add contract type.']
      throw new Error(messages.join(' '))
    }

    return json.data as ContractTypeWithWorkflow
  }

  async function fetchAssignableRoles(): Promise<AssignableRole[] | null> {
    try {
      const res = await fetch(`${apiBase()}/workflows/assignable-roles`, { headers: authHeaders() })
      if (!res.ok) throw new Error('Failed to load roles.')
      const json = await res.json()
      return json.data || []
    } catch (err) {
      error.value = err instanceof Error ? err.message : 'Failed to load roles.'
      return null
    }
  }

  async function fetchWorkflow(id: number): Promise<Workflow | null> {
    try {
      const res = await fetch(`${apiBase()}/workflows/${id}`, { headers: authHeaders() })
      if (!res.ok) throw new Error('Failed to load workflow.')
      const json = await res.json()
      return json.data as Workflow
    } catch (err) {
      error.value = err instanceof Error ? err.message : 'Failed to load workflow.'
      return null
    }
  }

  /**
   * Create or update a workflow. Throws with a readable message (built
   * from the backend's Laravel validation error bag) on failure, so the
   * editor can surface exactly which step/role is missing a permission
   * (decision #6) or which contract type already has an active workflow
   * (decision #9).
   */
  async function saveWorkflow(payload: WorkflowSavePayload, workflowId?: number): Promise<Workflow> {
    const url = workflowId ? `${apiBase()}/workflows/${workflowId}` : `${apiBase()}/workflows`
    const method = workflowId ? 'PUT' : 'POST'

    const res = await fetch(url, {
      method,
      headers: authHeaders(),
      credentials: 'same-origin',
      body: JSON.stringify(payload),
    })

    const json = await res.json().catch(() => ({}))

    if (!res.ok) {
      if (json.password_verification_required) {
        const err = new Error(json.message || 'Password verification required.') as Error & { passwordRequired?: boolean }
        err.passwordRequired = true
        throw err
      }
      const messages = json.errors
        ? Object.values(json.errors as Record<string, string[]>).flat()
        : [json.message || 'Failed to save workflow.']
      throw new Error(messages.join(' '))
    }

    lastSaveMeta.value = json.meta ?? null
    return json.data as Workflow
  }

  async function duplicateWorkflow(
    sourceWorkflowId: number,
    options: { newContractTypeName?: string; targetContractTypeId?: number; name: string },
  ): Promise<Workflow> {
    const res = await fetch(`${apiBase()}/workflows/${sourceWorkflowId}/duplicate`, {
      method: 'POST',
      headers: authHeaders(),
      credentials: 'same-origin',
      body: JSON.stringify({
        ...(options.newContractTypeName ? { new_contract_type_name: options.newContractTypeName } : {}),
        ...(options.targetContractTypeId ? { target_contract_type_id: options.targetContractTypeId } : {}),
        name: options.name,
      }),
    })

    const json = await res.json().catch(() => ({}))
    if (!res.ok) {
      const messages = json.errors
        ? Object.values(json.errors as Record<string, string[]>).flat()
        : [json.message || 'Failed to create workflow from template.']
      throw new Error(messages.join(' '))
    }
    return json.data as Workflow
  }

  async function deactivateWorkflow(
    workflowId: number,
    reason: string,
    editAuthToken?: string | null,
  ): Promise<{ workflow: Workflow; fallbackContractsCount: number }> {
    const res = await fetch(`${apiBase()}/workflows/${workflowId}/deactivate`, {
      method: 'POST',
      headers: authHeaders(),
      credentials: 'same-origin',
      body: JSON.stringify({
        reason,
        ...(editAuthToken ? { edit_auth_token: editAuthToken } : {}),
      }),
    })

    const json = await res.json().catch(() => ({}))
    if (!res.ok) {
      if (json.password_verification_required) {
        const err = new Error(json.message || 'Password verification required.') as Error & { passwordRequired?: boolean }
        err.passwordRequired = true
        throw err
      }
      const messages = json.errors
        ? Object.values(json.errors as Record<string, string[]>).flat()
        : [json.message || 'Failed to deactivate workflow.']
      throw new Error(messages.join(' '))
    }

    return {
      workflow: json.data as Workflow,
      fallbackContractsCount: Number(json.meta?.fallback_contracts_count ?? 0),
    }
  }

  async function reactivateContractType(contractTypeId: number): Promise<ContractTypeWithWorkflow> {
    const res = await fetch(`${apiBase()}/workflows/contract-types/${contractTypeId}/reactivate`, {
      method: 'POST',
      headers: authHeaders(),
      credentials: 'same-origin',
    })

    const json = await res.json().catch(() => ({}))
    if (!res.ok) {
      throw new Error(json.message || 'Failed to reactivate contract type.')
    }
    return json.data as ContractTypeWithWorkflow
  }

  async function deleteWorkflow(workflowId: number, reason: string): Promise<void> {
    const res = await fetch(`${apiBase()}/workflows/${workflowId}`, {
      method: 'DELETE',
      headers: authHeaders(),
      credentials: 'same-origin',
      body: JSON.stringify({ reason }),
    })

    if (!res.ok) {
      const json = await res.json().catch(() => ({}))
      throw new Error(json.message || 'Failed to delete workflow.')
    }
  }

  async function verifyWorkflowEditPassword(contractTypeId: number, password: string): Promise<string> {
    const res = await fetch(`${apiBase()}/workflows/verify-edit-password`, {
      method: 'POST',
      headers: authHeaders(),
      credentials: 'same-origin',
      body: JSON.stringify({ contract_type_id: contractTypeId, password }),
    })
    const json = await res.json().catch(() => ({}))
    if (!res.ok) {
      throw new Error(json.message || 'Password verification failed.')
    }
    const token = json.data?.edit_auth_token as string
    if (token) {
      editAuthTokens.set(contractTypeId, token)
    }
    return token
  }

  function getStoredEditAuthToken(contractTypeId: number): string | null {
    return editAuthTokens.get(contractTypeId) ?? null
  }

  function clearStoredEditAuthToken(contractTypeId: number): void {
    editAuthTokens.delete(contractTypeId)
  }

  async function fetchAffectedContracts(
    contractTypeId: number,
  ): Promise<{ contracts: AffectedWorkflowContract[]; approved_or_completed_count: number }> {
    const res = await fetch(`${apiBase()}/workflows/contract-types/${contractTypeId}/affected-contracts`, {
      headers: authHeaders(),
      credentials: 'same-origin',
    })
    const json = await res.json().catch(() => ({}))
    if (!res.ok) {
      throw new Error(json.message || 'Failed to load contracts for this contract type.')
    }
    return json.data ?? { contracts: [], approved_or_completed_count: 0 }
  }

  async function deleteContractType(
    contractTypeId: number,
    reason: string,
  ): Promise<{ mode: 'deleted' | 'archived'; message: string }> {
    const res = await fetch(`${apiBase()}/workflows/contract-types/${contractTypeId}`, {
      method: 'DELETE',
      headers: authHeaders(),
      credentials: 'same-origin',
      body: JSON.stringify({ reason }),
    })
    const json = await res.json().catch(() => ({}))
    if (!res.ok) {
      const messages = json.errors
        ? Object.values(json.errors as Record<string, string[]>).flat()
        : [json.message || 'Failed to delete contract type.']
      throw new Error(messages.join(' '))
    }
    return json as { mode: 'deleted' | 'archived'; message: string }
  }

  async function restartContractWorkflow(
    contractId: string,
    reason: string,
  ): Promise<{ instance_id: number; run_number: number }> {
    const res = await fetch(`${apiBase()}/contracts/${contractId}/approval-restart`, {
      method: 'POST',
      headers: authHeaders(),
      credentials: 'same-origin',
      body: JSON.stringify({ reason }),
    })
    const json = await res.json().catch(() => ({}))
    if (!res.ok) {
      throw new Error(json.message || 'Failed to restart contract workflow.')
    }
    return json.data
  }

  return {
    loading,
    error,
    contractTypes,
    lastSaveMeta,
    fetchContractTypesWithWorkflows,
    createContractType,
    fetchAssignableRoles,
    fetchWorkflow,
    saveWorkflow,
    duplicateWorkflow,
    deactivateWorkflow,
    reactivateContractType,
    deleteWorkflow,
    verifyWorkflowEditPassword,
    getStoredEditAuthToken,
    clearStoredEditAuthToken,
    fetchAffectedContracts,
    deleteContractType,
    restartContractWorkflow,
  }
}
