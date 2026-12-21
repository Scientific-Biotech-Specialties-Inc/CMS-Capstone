export type ActionType =
  | 'Contract Created'  | 'Contract Updated' | 'Contract Approved'
  | 'Contract Deleted'  | 'User Created'     | 'User Updated'
  | 'User Deleted'      | 'Partner Added'    | 'Partner Updated'
  | 'Role Updated'      | 'Settings Changed' | 'Login'
  | 'created'           | 'updated'          | 'deleted'
  | 'user_created'      | 'Login Success'    | 'Login Failed'
  | 'Logout'            | 'Document Uploaded'| 'Document Deleted'
  | 'Email Sent'        | 'Email Skipped'    | 'Email Failed'
  | 'profile_updated'   | 'Role_Permission_Updated' | 'permission_denied'
  | 'Playbook Clause Updated' | 'Playbook Clause Created'
  | 'workflow_created' | 'workflow_updated' | 'workflow_activated'
  | 'workflow_deactivated' | 'workflow_deleted'
  | 'contract_type_created' | 'contract_type_updated'
  | 'contract_type_deleted' | 'contract_type_archived'
  | 'approval_instance_restarted' | 'approval_task_reassigned'
  | 'approval_task_escalated' | 'approval_task_admin_override'
  | 'approval_step_nudged' | 'role_fallback_updated'
  | 'role_fallback_deleted' | 'proxy_delegation_created'
  | 'role_ai_permissions_updated' | 'backup_settings_updated'
  | 'database_backup_deleted'

export interface LogEntry {
  id: string
  source: 'cms' | 'auth'
  user_id: number
  user_name: string
  role?: string
  user_email?: string
  action: ActionType
  entity_type: string
  description: string
  performed_at: string
  old_data?: any
  new_data?: any
}

export const actionOptions: Array<ActionType | 'All'> = [
  'All',
  'created',
  'updated',
  'deleted',
  'user_created',
  'Login Success',
  'Login Failed',
  'Logout',
  'Contract Created',
  'Contract Updated',
  'Contract Approved',
  'Contract Deleted',
  'User Created',
  'User Updated',
  'User Deleted',
  'Partner Added',
  'Partner Updated',
  'Role Updated',
  'Settings Changed',
  'Login',
  'Document Uploaded',
  'Document Deleted',
  'Email Sent',
  'Email Skipped',
  'Email Failed',
  'profile_updated',
  'Role_Permission_Updated',
  'permission_denied',
  'Playbook Clause Updated',
  'Playbook Clause Created',
  'workflow_created',
  'workflow_updated',
  'workflow_activated',
  'workflow_deactivated',
  'workflow_deleted',
  'contract_type_created',
  'contract_type_updated',
  'contract_type_deleted',
  'contract_type_archived',
  'approval_instance_restarted',
  'approval_task_reassigned',
  'approval_task_escalated',
  'approval_task_admin_override',
  'approval_step_nudged',
  'role_fallback_updated',
  'role_fallback_deleted',
  'proxy_delegation_created',
  'role_ai_permissions_updated',
  'backup_settings_updated',
  'database_backup_deleted',
]

export const actionBadge: Record<ActionType, string> = {
  'Contract Created':  'bg-emerald-50 text-emerald-700 border-emerald-200',
  'Contract Updated':  'bg-brand-blue/8 text-brand-blue border-brand-blue/20',
  'Contract Approved': 'bg-brand-navy/8 text-brand-navy border-brand-navy/20',
  'Contract Deleted':  'bg-red-50 text-red-600 border-red-200',
  'User Created':      'bg-emerald-50 text-emerald-700 border-emerald-200',
  'User Updated':      'bg-brand-blue/8 text-brand-blue border-brand-blue/20',
  'User Deleted':      'bg-red-50 text-red-600 border-red-200',
  'Partner Added':     'bg-emerald-50 text-emerald-700 border-emerald-200',
  'Partner Updated':   'bg-brand-blue/8 text-brand-blue border-brand-blue/20',
  'Role Updated':      'bg-amber-50 text-amber-700 border-amber-200',
  'Settings Changed':  'bg-amber-50 text-amber-700 border-amber-200',
  'Login':             'bg-black/4 text-black/45 border-black/10',
  'created':           'bg-emerald-50 text-emerald-700 border-emerald-200',
  'updated':           'bg-brand-blue/8 text-brand-blue border-brand-blue/20',
  'deleted':           'bg-red-50 text-red-600 border-red-200',
  'user_created':      'bg-indigo-50 text-indigo-700 border-indigo-200',
  'Login Success':     'bg-teal-50 text-teal-700 border-teal-200',
  'Login Failed':      'bg-rose-50 text-rose-700 border-rose-200',
  'Logout':            'bg-slate-50 text-slate-700 border-slate-200',
  'Document Uploaded': 'bg-emerald-50 text-emerald-700 border-emerald-200',
  'Document Deleted':  'bg-red-50 text-red-600 border-red-200',
  'Email Sent':        'bg-emerald-50 text-emerald-700 border-emerald-200',
  'Email Skipped':     'bg-black/4 text-black/35 border-black/8',
  'Email Failed':      'bg-red-50 text-red-700 border-red-200',
  'profile_updated':   'bg-brand-blue/8 text-brand-blue border-brand-blue/20',
  'Role_Permission_Updated': 'bg-amber-50 text-amber-700 border-amber-200',
  'permission_denied': 'bg-red-50 text-red-600 border-red-200',
  'Playbook Clause Updated': 'bg-amber-50 text-amber-700 border-amber-200',
  'Playbook Clause Created': 'bg-emerald-50 text-emerald-700 border-emerald-200',
  'workflow_created':             'bg-emerald-50 text-emerald-700 border-emerald-200',
  'workflow_updated':             'bg-brand-blue/8 text-brand-blue border-brand-blue/20',
  'workflow_activated':           'bg-emerald-50 text-emerald-700 border-emerald-200',
  'workflow_deactivated':         'bg-amber-50 text-amber-700 border-amber-200',
  'workflow_deleted':             'bg-red-50 text-red-600 border-red-200',
  'contract_type_created':        'bg-emerald-50 text-emerald-700 border-emerald-200',
  'contract_type_updated':        'bg-brand-blue/8 text-brand-blue border-brand-blue/20',
  'contract_type_deleted':        'bg-red-50 text-red-600 border-red-200',
  'contract_type_archived':       'bg-amber-50 text-amber-700 border-amber-200',
  'approval_instance_restarted':  'bg-brand-navy/8 text-brand-navy border-brand-navy/20',
  'approval_task_reassigned':     'bg-brand-blue/8 text-brand-blue border-brand-blue/20',
  'approval_task_escalated':      'bg-amber-50 text-amber-700 border-amber-200',
  'approval_task_admin_override': 'bg-brand-navy/10 text-brand-navy border-brand-navy/25',
  'approval_step_nudged':         'bg-brand-blue/8 text-brand-blue border-brand-blue/20',
  'role_fallback_updated':        'bg-brand-blue/8 text-brand-blue border-brand-blue/20',
  'role_fallback_deleted':        'bg-red-50 text-red-600 border-red-200',
  'proxy_delegation_created':     'bg-brand-navy/8 text-brand-navy border-brand-navy/20',
  'role_ai_permissions_updated':  'bg-amber-50 text-amber-700 border-amber-200',
  'backup_settings_updated':      'bg-amber-50 text-amber-700 border-amber-200',
  'database_backup_deleted':      'bg-red-50 text-red-600 border-red-200',
}

const actionMap: Record<string, string> = {
  profile_updated: 'Profile Updated',
  Role_Permission_Updated: 'Role Permission Updated',
  permission_denied: 'Permission Denied',
  playbook_clause_updated: 'Playbook Clause Updated',
  playbook_clause_created: 'Playbook Clause Created',
  user_created: 'User Created',
  created: 'Created',
  updated: 'Updated',
  workflow_created: 'Workflow Created',
  workflow_updated: 'Workflow Updated',
  workflow_activated: 'Workflow Activated',
  workflow_deactivated: 'Workflow Deactivated',
  workflow_deleted: 'Workflow Deleted',
  contract_type_created: 'Contract Type Created',
  contract_type_updated: 'Contract Type Reactivated',
  contract_type_deleted: 'Contract Type Deleted',
  contract_type_archived: 'Contract Type Archived',
  approval_instance_restarted: 'Approval Restarted',
  approval_task_reassigned: 'Task Reassigned',
  approval_task_escalated: 'Task Escalated',
  approval_task_admin_override: 'Admin Override',
  approval_step_nudged: 'Approval Nudged',
  role_fallback_updated: 'Role Fallback Updated',
  role_fallback_deleted: 'Role Fallback Deleted',
  proxy_delegation_created: 'Proxy Assigned',
  role_ai_permissions_updated: 'AI Permissions Updated',
  backup_settings_updated: 'Backup Settings Updated',
  database_backup_deleted: 'Backup Deleted',
  deleted: 'Deleted'
}

export function formatAction(action: string): string {
  if (!action) return ''
  if (actionMap[action]) return actionMap[action]
  return action
    .replace(/_/g, ' ')
    .replace(/\b\w/g, c => c.toUpperCase())
}
