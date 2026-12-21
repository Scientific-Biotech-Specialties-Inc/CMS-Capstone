export interface PlaybookClause {
  id: number
  clause_code: string
  title: string
  standard_text: string
  category: string
  is_active: boolean
  last_edit_remark?: string | null
  updated_by?: number | null
  updated_by_name?: string | null
  updated_at?: string | null
}

export interface PlaybookClauseAuditEntry {
  audit_id: number
  action: string
  user_id: number | null
  user_name: string | null
  user_email: string | null
  user_role: string | null
  old_data: Record<string, unknown> | null
  new_data: Record<string, unknown> | null
  performed_at: string
}

export interface PlaybookClauseSavePayload {
  clause_code?: string
  title: string
  category: string
  standard_text: string
  is_active: boolean
  remark: string
  password: string
}
