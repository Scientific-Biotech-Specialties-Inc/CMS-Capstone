import type { ContractWithDays } from '@/types/contract'

export type SortDirection = 'desc' | 'asc'

/**
 * Canonical workflow & approval status hierarchies across all modules.
 * Execution stages strictly progress from SBSI Review -> Notarized PDF.
 */
export const APPROVAL_STATUS_HIERARCHY = [
  'Draft',
  'Pending',
  'Approved',
  'Rejected',
] as const

export const EXECUTION_STATUS_HIERARCHY = [
  'SBSI Review',
  'Client Review',
  'For Signing',
  'Signed',
  'Notarized PDF',
] as const

export const REQUEST_STATUS_HIERARCHY = [
  'Pending',
  'Under Review',
  'Approved',
  'Rejected',
] as const

export const AMENDMENT_STATUS_HIERARCHY = [
  'Pending',
  'Approved',
  'Rejected',
] as const

export const MARGIN_STATUS_HIERARCHY = [
  'Healthy',
  'Watch',
  'Over Budget',
  'No Value Set',
] as const

export type ContractGroupKey =
  | 'draft'
  | 'pending'
  | 'expiring'
  | 'active'
  | 'expired'
  | 'rejected'

export interface ContractGroupMeta {
  key: ContractGroupKey
  label: string
  /** Section accent bar colour. Semantic DESIGN.md status colour. */
  hex: string
}

export const CONTRACT_GROUPS: ContractGroupMeta[] = [
  { key: 'draft',    label: 'Draft',            hex: '#2E85D8' },
  { key: 'pending',  label: 'Pending Approval', hex: '#F59E0B' },
  { key: 'expiring', label: 'Expiring Soon',    hex: '#F59E0B' },
  { key: 'active',   label: 'Active',           hex: '#10B981' },
  { key: 'expired',  label: 'Expired',          hex: '#EF4444' },
  { key: 'rejected', label: 'Rejected',         hex: '#EF4444' },
]

const EXPIRING_THRESHOLD_DAYS = 30

function normaliseDays(days: number): number {
  return Number.isFinite(days) ? days : Number.POSITIVE_INFINITY
}

export function contractGroup(c: ContractWithDays): ContractGroupKey {
  if (c.approvalStatus === 'Draft') return 'draft'
  if (c.approvalStatus === 'Rejected') return 'rejected'
  if (c.approvalStatus === 'Pending') return 'pending'

  const days = normaliseDays(c.days)
  if (days < 0) return 'expired'
  if (days <= EXPIRING_THRESHOLD_DAYS) return 'expiring'
  return 'active'
}

export function groupCounts(list: ContractWithDays[]): Record<ContractGroupKey, number> {
  const counts: Record<ContractGroupKey, number> = {
    draft: 0, pending: 0, expiring: 0, active: 0, expired: 0, rejected: 0,
  }
  for (const c of list) counts[contractGroup(c)]++
  return counts
}

function toTimestamp(iso: string | null | undefined): number | null {
  if (!iso) return null
  const ms = Date.parse(iso)
  return Number.isFinite(ms) ? ms : null
}

/**
 * Chronological sort by creation timestamp with numeric ID tie-breaker.
 * Default (`dir = 'desc'`) places newly created records first.
 */
export function sortByCreatedAt<T>(
  items: readonly T[],
  dir: SortDirection = 'desc',
  getCreatedAt: (item: T) => string | null | undefined,
  getNumericId?: (item: T) => number | undefined,
): T[] {
  const factor = dir === 'asc' ? 1 : -1
  return [...items].sort((a, b) => {
    const tA = toTimestamp(getCreatedAt(a))
    const tB = toTimestamp(getCreatedAt(b))

    if (tA !== null && tB !== null && tA !== tB) {
      return (tA - tB) * factor
    }
    if (tA !== null && tB === null) return -1 * factor
    if (tA === null && tB !== null) return 1 * factor

    if (getNumericId) {
      const idA = getNumericId(a) ?? 0
      const idB = getNumericId(b) ?? 0
      if (idA !== idB) return (idA - idB) * factor
    }

    return 0
  })
}

function numericContractKey(c: Pick<ContractWithDays, 'contractDbId' | 'id'>): number {
  if (typeof c.contractDbId === 'number' && Number.isFinite(c.contractDbId)) {
    return c.contractDbId
  }
  const parsed = Number(String(c.id).replace(/\D+/g, ''))
  return Number.isFinite(parsed) ? parsed : 0
}

/**
 * Sort contracts newly created first by default (`dir = 'desc'`), or oldest first (`dir = 'asc'`).
 */
export function sortContractsChronologically<T extends ContractWithDays>(
  list: readonly T[],
  dir: SortDirection = 'desc',
): T[] {
  return sortByCreatedAt(
    list,
    dir,
    c => c.createdAt ?? c.startDate,
    c => numericContractKey(c),
  )
}

/** Backward-compatible alias keeping newly-created-first default ordering. */
export function sortContractsForAll<T extends ContractWithDays>(
  list: readonly T[],
  dir: SortDirection = 'desc',
): T[] {
  return sortContractsChronologically(list, dir)
}

export interface ContractMarginSortable {
  contractId: number
  approvalStatus?: string | null
  workflowStatus?: string | null
  totalContractValue: number | null
  createdAt?: string | null
  startDate: string | null
}

function marginPriorityTier(item: ContractMarginSortable): number {
  const isApproved = (item.approvalStatus ?? 'Approved').toLowerCase() === 'approved'
  const hasValue = item.totalContractValue !== null && Number.isFinite(item.totalContractValue) && item.totalContractValue > 0

  if (isApproved && hasValue) return 0
  if (!isApproved && hasValue) return 1
  if (isApproved && !hasValue) return 2
  return 3
}

function isExecutedStage(workflowStatus: string | null | undefined): boolean {
  return workflowStatus === 'Signed' || workflowStatus === 'Notarized PDF'
}

/**
 * Priority sort for Contract Margins:
 *   0. Approved + With Value (Signed / Notarized PDF prioritized first)
 *   1. Pending  + With Value
 *   2. Approved + No Value
 *   3. Pending  + No Value
 * Tie-breaker: createdAt/startDate (respecting sort direction), then contractId.
 */
export function sortContractMargins<T extends ContractMarginSortable>(
  items: readonly T[],
  dir: SortDirection = 'desc',
): T[] {
  const factor = dir === 'asc' ? 1 : -1
  return [...items].sort((a, b) => {
    const tierDiff = marginPriorityTier(a) - marginPriorityTier(b)
    if (tierDiff !== 0) return tierDiff

    if (marginPriorityTier(a) === 0) {
      const execA = isExecutedStage(a.workflowStatus) ? 0 : 1
      const execB = isExecutedStage(b.workflowStatus) ? 0 : 1
      if (execA !== execB) return execA - execB
    }

    const tA = toTimestamp(a.createdAt ?? a.startDate)
    const tB = toTimestamp(b.createdAt ?? b.startDate)
    if (tA !== null && tB !== null && tA !== tB) return (tA - tB) * factor
    if (tA !== null && tB === null) return -1 * factor
    if (tA === null && tB !== null) return 1 * factor

    return (a.contractId - b.contractId) * factor
  })
}
