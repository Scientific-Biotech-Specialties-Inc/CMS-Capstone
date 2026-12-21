export type ContractWorkflowStatus = 'SBSI Review' | 'Client Review' | 'For Signing' | 'Signed' | 'Notarized PDF'
export type ContractApprovalStatus  = 'Draft' | 'Pending' | 'Approved' | 'Rejected'

export interface UploadedDoc {
  file?:       File
  name:        string
  size:        number
  type:        'pdf' | 'docx'
  previewUrl?: string
  id?:         string
  uploadStatus?: 'uploading' | 'scanning' | 'success' | 'error'
  errorMessage?: string
  scanWarning?: string
  category?: 'draft' | 'signed' | 'notarized'
  isCurrentDraft?: boolean
  isPrimary?: boolean
  signerName?: string | null
  replacesDocumentId?: string | null
  replacesDocumentName?: string | null
  hasEditorHtml?: boolean
  fileAvailable?: boolean
  fileStatus?: string | null
  uploadKey?: string
}
export type ContractRegion = 'Luzon' | 'Visayas' | 'Mindanao'
export type FilterTab = 'all' | 'draft' | ContractLifecycleStatus
export type StatusFilter   = '' | ContractApprovalStatus | ContractWorkflowStatus

export type EquipmentItemLockableField =
  | 'itemCode'
  | 'description'
  | 'serialNo'
  | 'sbuNumber'
  | 'equipmentName'
  | 'brand'
  | 'model'

export interface EquipmentItem {
  productId?:    number | null
  itemCode?:     string
  description?:  string
  serialNo?:     string
  sbuNumber?:    string
  equipmentName: string
  brand:         string
  model:         string
  fromPrs?:      boolean
  lockedFields?: EquipmentItemLockableField[]
}

export interface Contract {
  prsClosingOutcome?: 'Won' | 'Loss' | 'Follow-up' | null
  productSnapshot?: {
    category: string
    manufacturer: string | null
    model: string | null
  } | null
  id:              string
  contractCode?:   string
  contractDbId?:   number
  businessPartner: string
  category:        string
  itemCode:        string
  description:     string
  serialNo:        string
  sbuNumber?:      string
  sbsiBranch?:     string
  equipmentName?:  string
  brand?:          string
  model?:          string
  equipmentItems?: EquipmentItem[]
  region:          ContractRegion
  startDate:       string
  endDate:         string
  createdAt?:      string | null
  approvalStatus:  ContractApprovalStatus
  workflowStatus:  ContractWorkflowStatus | null
  signedDocumentId?: string | null
  notarizedDocumentId?: string | null
  lifecycleStatus?: ContractLifecycleStatus
  isExpiredReadOnly?: boolean
  executionRequired?: boolean
  hasPendingApprovalWorkflow?: boolean
  hasCategoryWorkflow?: boolean
  contractLink:    string
  createdBy:       string
  createdById?:    number | null
  docs:            UploadedDoc[]
  rejectionReason?: string
  prsActivityId?:  number
  sourceSystem?: string | null
  sourceReferenceId?: string | null
  supportingExpenseSummary?: SupportingExpenseSummary | null
}

export interface SupportingExpenseItem {
  date: string
  amount: number
  reference: string
}

export interface SupportingExpenseSummary {
  vendorName: string
  tinNumber: string | null
  occurrenceCount: number
  totalSpend: number
  periodStart: string
  periodEnd: string
  expenseItems: SupportingExpenseItem[]
}

/** A contract decorated with its computed remaining days (shared by the contract lists). */
export type ContractWithDays = Contract & { days: number }

export const approvalStatusBadge: Record<ContractApprovalStatus, string> = {
  'Draft':    'bg-slate-100 text-slate-700 border-slate-300',
  'Pending':  'bg-black/5 text-black/50 border-black/10',
  'Approved': 'bg-emerald-50 text-emerald-700 border-emerald-200',
  'Rejected': 'bg-red-50 text-red-600 border-red-200',
}

export const workflowStatusBadge: Record<ContractWorkflowStatus, string> = {
  'SBSI Review':   'bg-amber-50 text-amber-700 border-amber-200',
  'Client Review': 'bg-brand-blue/8 text-brand-blue border-brand-blue/25',
  'For Signing':   'bg-brand-navy/8 text-brand-navy border-brand-navy/25',
  'Signed':        'bg-emerald-50 text-emerald-700 border-emerald-200',
  'Notarized PDF': 'bg-black/5 text-black/60 border-black/12',
}

export function remainingDays(endDate: string): number {
  const end   = new Date(endDate)
  const today = new Date()
  today.setHours(0, 0, 0, 0)
  end.setHours(0, 0, 0, 0)
  return Math.floor((end.getTime() - today.getTime()) / 86_400_000)
}

export function formatRemainingTime(endDateStr: string): string {
  if (!endDateStr) return '—'
  const end = new Date(endDateStr)
  const today = new Date()
  today.setHours(0, 0, 0, 0)
  end.setHours(0, 0, 0, 0)

  const diffTime = end.getTime() - today.getTime()
  const diffDays = Math.floor(diffTime / 86_400_000)

  if (diffDays === 0) {
    return '0 days'
  }

  const isOverdue = diffDays < 0
  const targetDate = isOverdue ? today : end
  const baseDate = isOverdue ? end : today

  let years = targetDate.getFullYear() - baseDate.getFullYear()
  let months = targetDate.getMonth() - baseDate.getMonth()
  let days = targetDate.getDate() - baseDate.getDate()

  if (days < 0) {
    const prevMonth = new Date(targetDate.getFullYear(), targetDate.getMonth(), 0)
    days += prevMonth.getDate()
    months -= 1
  }

  if (months < 0) {
    months += 12
    years -= 1
  }

  const totalMonths = years * 12 + months

  const parts: string[] = []
  if (totalMonths > 0) {
    parts.push(`${totalMonths} ${totalMonths === 1 ? 'month' : 'months'}`)
  }
  if (days > 0) {
    parts.push(`${days} ${days === 1 ? 'day' : 'days'}`)
  }

  const resultStr = parts.join(', ') || '0 days'
  return isOverdue ? `${resultStr} overdue` : `${resultStr} left`
}

export function fmtDate(iso: string): string {
  return new Date(iso).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })
}

export type ContractLifecycleStatus = 'active' | 'expiring' | 'expired' | 'inactive' | 'pending_execution'

export const EXPIRING_THRESHOLD_DAYS = 30

export function deriveLifecycleStatus(days: number, approvalStatus?: ContractApprovalStatus): ContractLifecycleStatus {
  if (approvalStatus && approvalStatus !== 'Approved') return 'inactive'
  if (days < 0) return 'expired'
  if (days <= EXPIRING_THRESHOLD_DAYS) return 'expiring'
  return 'active'
}

export function contractLifecycle(contract: ContractWithDays): ContractLifecycleStatus {
  return contract.lifecycleStatus ?? deriveLifecycleStatus(contract.days, contract.approvalStatus)
}

export function isContractSignedLocked(
  contract?: Pick<Contract, 'workflowStatus' | 'signedDocumentId' | 'notarizedDocumentId' | 'docs'> | null,
): boolean {
  if (!contract) return false
  if (contract.signedDocumentId || contract.notarizedDocumentId) return true
  if (contract.workflowStatus === 'Signed' || contract.workflowStatus === 'Notarized PDF') return true
  return Boolean(
    contract.docs?.some(
      d => d.category === 'signed' || d.category === 'notarized' || Boolean(d.isPrimary),
    ),
  )
}

