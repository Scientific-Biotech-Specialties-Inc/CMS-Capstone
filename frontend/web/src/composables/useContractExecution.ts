import { ref } from 'vue'
import { useAuth } from '@/composables/useAuth'
import type { ContractWorkflowStatus } from '@/types/contract'

export type ExecutionAction = 'submit' | 'confirm' | 'return' | 'pause' | 'resume' | 'revise'

export interface ExecutionEvent {
  id: number
  action: ExecutionAction
  stage: ContractWorkflowStatus
  state: 'recorded' | 'pending' | 'confirmed' | 'returned' | 'superseded'
  document_id: string | null
  draft_document_id: string | null
  review_document_id?: string | null
  document_name?: string | null
  document_type?: string | null
  document_size?: number | null
  document_category?: string | null
  created_at: string
  submitted_by_name?: string | null
  reviewer_roles?: string[]
  reason: string | null
}

export function stageRequiresDocument(stage?: ContractWorkflowStatus | null): boolean {
  return stage === 'For Signing' || stage === 'Signed'
}

export function nextExecutionStage(stage?: ContractWorkflowStatus | null): ContractWorkflowStatus | null {
  const next: Partial<Record<ContractWorkflowStatus, ContractWorkflowStatus>> = {
    'SBSI Review': 'Client Review',
    'Client Review': 'For Signing',
    'For Signing': 'Signed',
    'Signed': 'Notarized PDF',
  }
  return stage ? (next[stage] ?? null) : null
}

export interface ExecutionState {
  enabled: boolean
  stage: ContractWorkflowStatus | null
  paused: boolean
  expired_locked?: boolean
  awaiting_confirmation: boolean
  draft_document_id: string | null
  signed_document_id?: string | null
  notarized_document_id?: string | null
  pending: ExecutionEvent | null
  history: ExecutionEvent[]
  allowed: Record<'submit' | 'confirm' | 'pause' | 'resume' | 'revise' | 'auto_confirm', boolean>
}

export class ExecutionSubmitError extends Error {
  status: number

  constructor(message: string, status = 0) {
    super(message)
    this.name = 'ExecutionSubmitError'
    this.status = status
  }
}

function parseJsonSafe(raw: string): Record<string, unknown> | null {
  if (!raw) return null
  try {
    return JSON.parse(raw) as Record<string, unknown>
  } catch {
    return null
  }
}

function formatExecutionError(status: number, json: Record<string, unknown> | null): string {
  const validation = json?.errors as Record<string, string[]> | undefined
  const firstValidation = Object.values(validation ?? {}).flat()[0]
  if (firstValidation) return firstValidation

  const serverMessage = typeof json?.message === 'string' && json.message.trim() ? json.message.trim() : ''

  if (status === 413) {
    return 'The attached PDF exceeds the 10 MB upload limit. Please compress or split the document and try again.'
  }
  if (status === 409) {
    return serverMessage || 'This contract stage or submission has changed. Refreshing the latest status now.'
  }
  if (status === 403) {
    return serverMessage || 'You do not have permission to perform this execution action.'
  }
  if (status >= 500) {
    return 'The server encountered a temporary error while processing your PDF submission. Please wait a moment and try again.'
  }
  return serverMessage || 'The execution action could not be saved.'
}

export function useContractExecution(id: string) {
  const { state: auth } = useAuth()
  const state = ref<ExecutionState | null>(null)
  const loading = ref(true)
  const loadError = ref('')
  const base = import.meta.env.VITE_CONTRACT_API_URL
  const url = `${base}/contracts/${encodeURIComponent(id)}/execution`
  const headers = () => ({ Accept: 'application/json', Authorization: `Bearer ${auth.token}` })

  async function load() {
    loading.value = true
    loadError.value = ''
    try {
      const response = await fetch(url, { headers: headers() })
      if (!response.ok) throw new Error('Execution workflow could not be loaded.')
      state.value = (await response.json()).data
    } catch {
      loadError.value = 'Execution workflow could not be loaded.'
    } finally {
      loading.value = false
    }
  }

  async function submit(body: FormData) {
    let response: Response
    try {
      response = await fetch(url, { method: 'POST', body, headers: headers() })
    } catch {
      throw new ExecutionSubmitError('Unable to reach the server. Check your connection and try again.', 0)
    }

    const raw = await response.text()
    const json = parseJsonSafe(raw)
    if (!response.ok) {
      throw new ExecutionSubmitError(formatExecutionError(response.status, json), response.status)
    }
    if (!json || !('data' in json)) {
      throw new ExecutionSubmitError('Unexpected server response. Please refresh and verify the contract status.', response.status)
    }
    return json.data as ExecutionEvent
  }

  async function loadDraft(documentId: string) {
    let response: Response
    try {
      response = await fetch(`${base}/documents/${encodeURIComponent(documentId)}/file`, { headers: headers() })
    } catch {
      throw new ExecutionSubmitError('Unable to reach storage to load the PDF document.', 0)
    }
    if (!response.ok) {
      const json = parseJsonSafe(await response.text())
      const msg = typeof json?.message === 'string' ? json.message : ''
      if (response.status === 404) {
        throw new ExecutionSubmitError('The PDF file could not be found in storage. It may need to be re-uploaded.', 404)
      }
      if (response.status === 409) {
        throw new ExecutionSubmitError(msg || 'The PDF is still being scanned for security. Try again shortly.', 409)
      }
      if (response.status === 403) {
        throw new ExecutionSubmitError(msg || 'You do not have permission to open this PDF.', 403)
      }
      throw new ExecutionSubmitError('Unable to open the PDF document right now. Please try again.', response.status)
    }
    return response.arrayBuffer()
  }

  return { state, loading, loadError, load, submit, loadDraft }
}
