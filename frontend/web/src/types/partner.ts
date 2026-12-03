export type TabKey = 'partners' | 'suppliers'
export type Region = 'Luzon' | 'Visayas' | 'Mindanao'
export type Status = 'Active' | 'Inactive' | 'Suspended'
export type PartnerClassTier = 'Class A' | 'Class B' | 'Class C'

export interface Partner {
  id: string
  db_id?: number
  name: string
  industry: string
  region: Region | null
  classTier?: PartnerClassTier | null
  status: Status
  contactPerson: string
  email: string
  phone: string
  address: string
  linkedContracts?: LinkedContract[]
  bpCode?: string | null
  tinId?: string | null
  tinNumber?: string | null
  isAccredited?: boolean
  isFlagged?: boolean
  defaultExpenseCategory?: string | null
  contracts?: number
  totalValue?: string
  /** ISO date the partner/supplier record was created, if the API returns it. */
  createdAt?: string | null
}

export interface AddPartnerForm {
  name: string
  industry: string
  region: Region | ''
  classTier: PartnerClassTier | ''
  status: Status
  contactPerson: string
  email: string
  phone: string
  address: string
  tinNumber: string
}

export type EngagementStatus = 'active' | 'expiring' | 'expired' | 'inactive'

export interface LinkedContract {
  associationId: string
  contractId: string
  description: string
  businessPartner: string
  startDate: string
  endDate: string
  engagementStatus: EngagementStatus
  attachedBy: string  // display name
}

export const engagementBadge: Record<EngagementStatus, string> = {
  active: 'bg-emerald-50 text-emerald-700 border-emerald-200',
  expiring: 'bg-amber-50 text-amber-700 border-amber-200',
  expired: 'bg-black/5 text-black/40 border-black/10',
  inactive: 'bg-brand-navy/5 text-brand-navy/70 border-brand-navy/15',
}

export interface SuggestedVendor {
  suggestedVendorId: number
  vendorName: string
  tinNumber: string | null
  industry: string | null
  contactPerson: string | null
  contactNumber: string | null
  email: string | null
  address: string | null
  region: string | null
  defaultExpenseCategory: string | null
  sourceSystem: string
  sourceReceiptId: string | null
  status: 'Pending' | 'Approved' | 'Rejected'
  createdAt: string | null
}

export interface VendorReimbursement {
  id: number
  sermsReimbursementId: number
  referenceNo: string
  tinNumber: string | null
  vendorName: string
  category: string | null
  description: string | null
  amount: number
  status: string
  employeeName: string | null
  contractId: number | null
  expenseDate: string | null
  syncedAt: string | null
}

export interface VendorReimbursementMeta {
  sermsConnected: boolean
  count: number
  totalAmount: number
  syncedAt: string | null
}
