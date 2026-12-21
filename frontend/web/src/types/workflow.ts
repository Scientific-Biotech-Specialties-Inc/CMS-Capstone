// Dynamic Approval Workflow Engine (Phase 4) — Workflow Builder types.
// Mirrors contract-management's Workflow/WorkflowStep/WorkflowStepRole
// models (Phase 3). Roles are soft references to auth-module — this
// frontend never stores more than id + a display name snapshot for a role.

export type WorkflowStatus = 'draft' | 'active'
export type WorkflowStepMode = 'sequential' | 'parallel'
export type ResubmitMode = 'restart' | 'resume_at_rejected'
export type RestartScope = 'none' | 'selected_contracts' | 'all_in_progress'
export type ExecutionReviewStage = 'SBSI Review' | 'Client Review' | 'For Signing' | 'Signed'
export type ExecutionReviewers = Partial<Record<ExecutionReviewStage, WorkflowStepRole[]>>

export interface WorkflowStepRole {
  id?: number
  auth_role_id: number
  role_name: string
}

export interface WorkflowStep {
  id?: number
  order_index: number
  mode: WorkflowStepMode
  roles: WorkflowStepRole[]
}

export interface Workflow {
  id: number
  contract_type_id: number
  name: string
  status: WorkflowStatus
  has_runs: boolean
  resubmit_mode: ResubmitMode
  edit_remark?: string | null
  execution_reviewers?: ExecutionReviewers | null
  steps: WorkflowStep[]
}

export interface WorkflowSummary {
  id: number
  name: string
  status: WorkflowStatus
  resubmit_mode: ResubmitMode
  edit_remark?: string | null
  step_count: number
  updated_at: string | null
}

export interface ContractTypeWithWorkflow {
  contract_type_id: number
  contract_type_name: string
  is_active: boolean
  total_contracts_count?: number
  in_progress_contracts_count?: number
  active_workflow: WorkflowSummary | null
  draft_workflow: WorkflowSummary | null
}

// Minimal shape of an auth-module role, as returned by
// GET /workflows/assignable-roles (proxied from auth-service /admin/roles).
export interface AssignableRole {
  id: number
  name: string
  description?: string | null
  nav_group?: string | null
}

// Payload sent to POST /workflows and PUT /workflows/{id}.
export interface WorkflowSavePayload {
  contract_type_id: number
  name: string
  status: WorkflowStatus
  replace_active_workflow_id?: number
  replace_draft_workflow_id?: number
  resubmit_mode: ResubmitMode
  edit_remark?: string
  edit_auth_token?: string
  restart_scope?: RestartScope
  restart_contract_ids?: Array<number | string>
  execution_reviewers?: ExecutionReviewers
  steps: WorkflowStep[]
}

export interface WorkflowSaveMeta {
  restarted_count: number
  restarted_contracts: Array<{ contract_id: string; contract_db_id: number; run_number: number; instance_id: number }>
}

export interface AffectedWorkflowContract {
  contract_db_id: number
  contract_id: string
  bp_name: string
  instance_status: 'in_progress' | 'revisions_required' | 'legacy_pending'
  run_number: number
  current_step_roles: string[]
  workflow_id: number | null
  created_at: string | null
}

export interface RoleFallbackRule {
  id: number
  auth_role_id: number
  role_name_snapshot: string | null
  fallback_role_id: number | null
  fallback_role_name: string | null
  fallback_user_id: number | null
  fallback_user_name: string | null
  is_active: boolean
  updated_at?: string | null
}

export interface CoverageUser {
  id: number
  email: string
  first_name: string
  last_name: string
  role?: string | null
  department?: string | null
}

export interface StuckApprovalTask {
  task_id: number
  instance_id: number
  contract_id: string
  contract_db_id: number
  contract_type_id?: number | null
  bp_name: string
  auth_role_id: number
  role_name: string
  status: 'pending' | 'on_hold'
  stuck_reason: 'empty_role' | 'escalated' | 'stale'
  waiting_hours: number
  is_stale: boolean
  assigned_override_user_id: number | null
  override_reason: string | null
  escalated_at: string | null
  escalation_reason: string | null
  created_at: string | null
}

export interface ProxyDelegationPayload {
  role_id: number
  delegate_user_id: number
  delegator_user_id?: number | null
  start_date: string
  end_date: string
  reason: string
}
