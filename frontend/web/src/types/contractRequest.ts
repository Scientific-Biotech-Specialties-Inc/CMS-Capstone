import type { EquipmentItem, UploadedDoc, SupportingExpenseSummary } from './contract'

export type RequestStatus   = 'Pending' | 'Under Review' | 'Approved' | 'Rejected'
export type RequestFilterTab = 'all' | 'pending' | 'reviewing' | 'approved' | 'rejected'

export interface ContractRequest {
  id:               string
  contractId?:      string
  contractDbId?:    number
  hasPendingApprovalWorkflow?: boolean
  businessPartner:  string
  category:         string
  description:      string
  region:           'Luzon' | 'Visayas' | 'Mindanao'
  requestDate:      string
  startDate:        string
  endDate:          string
  status:           RequestStatus
  notes:            string
  rejectionReason:  string
  contractLink:     string
  createdBy:        string
  docs:             UploadedDoc[]
  itemCode:         string
  serialNo:         string
  sbuNumber?:       string
  sbsiBranch?:      string
  equipmentName?:   string
  brand?:           string
  model?:           string
  equipmentItems?:  EquipmentItem[]
  prsActivityId?:   number
  sourceSystem?:    string | null
  sourceReferenceId?: string | null
  supportingExpenseSummary?: SupportingExpenseSummary | null
}

export const requestStatusBadge: Record<RequestStatus, string> = {
  'Pending':      'bg-black/5 text-black/50 border-black/10',
  'Under Review': 'bg-brand-blue/8 text-brand-blue border-brand-blue/20',
  'Approved':     'bg-emerald-50 text-emerald-700 border-emerald-200',
  'Rejected':     'bg-red-50 text-red-600 border-red-200',
}

export function requestContractRouteId(
  request: Pick<ContractRequest, 'id' | 'contractId' | 'contractDbId'>
): string | number {
  return request.contractId ?? request.contractDbId ?? request.id.replace(/^REQ-/, '')
}

export function fmtReqDate(iso: string): string {
  return new Date(iso).toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' })
}
