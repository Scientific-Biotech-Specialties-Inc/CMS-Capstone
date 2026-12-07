import { localDateKey, parseLocalDate, type TimeFilterOption } from '@/composables/useTimeFilter'
import { contractLifecycle, type Contract } from '@/types/contract'
import type { ContractRequest } from '@/types/contractRequest'

export interface SparkPoint {
  index: number
  label: string
  value: number
}

export interface SparklineScopeOptions {
  timeFilter?: TimeFilterOption
  selectedYear?: number | null
  anchor?: Date
}

export interface PartnerAdditionBucket {
  key: 'today' | 'week' | 'month' | 'year'
  label: string
  partners: number
  suppliers: number
}

export interface PartnerLike {
  type: 'Partner' | 'Supplier'
  createdAt?: string | null
}

const MONTH_SHORT = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec']

function lastSixMonthBuckets(anchor = new Date()): { key: string; label: string; year: number; month: number }[] {
  const buckets: { key: string; label: string; year: number; month: number }[] = []
  for (let offset = 5; offset >= 0; offset--) {
    const d = new Date(anchor.getFullYear(), anchor.getMonth() - offset, 1)
    buckets.push({
      key: `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`,
      label: MONTH_SHORT[d.getMonth()] ?? '',
      year: d.getFullYear(),
      month: d.getMonth(),
    })
  }
  return buckets
}

/**
 * Builds a 6-month trend series from an arbitrary list of records with an optional date field.
 */
export function buildMonthlyCountSeries<T>(
  items: T[],
  getDate: (item: T) => string | null | undefined,
  predicate?: (item: T) => boolean,
  anchor = new Date(),
): SparkPoint[] {
  const buckets = lastSixMonthBuckets(anchor)
  const counts = new Map<string, number>(buckets.map(b => [b.key, 0]))

  for (const item of items) {
    if (predicate && !predicate(item)) continue
    const parsed = parseLocalDate(getDate(item))
    if (!parsed) continue
    const k = `${parsed.getFullYear()}-${String(parsed.getMonth() + 1).padStart(2, '0')}`
    if (counts.has(k)) {
      counts.set(k, (counts.get(k) ?? 0) + 1)
    }
  }

  return buckets.map((b, index) => ({
    index,
    label: b.label,
    value: counts.get(b.key) ?? 0,
  }))
}

function scopeBucketsAndKey(options: SparklineScopeOptions = {}) {
  const anchor = options.anchor ?? new Date()
  const { timeFilter = 'all', selectedYear = null } = options

  if (selectedYear !== null && selectedYear !== undefined) {
    const buckets = Array.from({ length: 12 }, (_, m) => ({
      key: `${selectedYear}-${String(m + 1).padStart(2, '0')}`,
      label: MONTH_SHORT[m] ?? '',
    }))
    const keyFor = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
    return { buckets, keyFor }
  }

  if (timeFilter === 'today') {
    const dayKey = localDateKey(anchor)
    const blockLabels = ['12am', '4am', '8am', '12pm', '4pm', '8pm']
    const buckets = blockLabels.map((label, block) => ({
      key: `${dayKey}-${block}`,
      label,
    }))
    const keyFor = (d: Date) => `${localDateKey(d)}-${Math.floor(d.getHours() / 4)}`
    return { buckets, keyFor }
  }

  if (timeFilter === 'week') {
    const day = anchor.getDay()
    const diffToMonday = day === 0 ? 6 : day - 1
    const monday = new Date(anchor.getFullYear(), anchor.getMonth(), anchor.getDate() - diffToMonday)
    const buckets = Array.from({ length: 7 }, (_, i) => {
      const d = new Date(monday.getFullYear(), monday.getMonth(), monday.getDate() + i)
      return {
        key: localDateKey(d),
        label: d.toLocaleString('en-US', { weekday: 'short' }),
      }
    })
    const keyFor = (d: Date) => localDateKey(d)
    return { buckets, keyFor }
  }

  if (timeFilter === 'month') {
    const firstOfLastMonth = new Date(anchor.getFullYear(), anchor.getMonth() - 1, 1)
    const daysInLastMonth = new Date(firstOfLastMonth.getFullYear(), firstOfLastMonth.getMonth() + 1, 0).getDate()
    const buckets = Array.from({ length: daysInLastMonth }, (_, i) => {
      const d = new Date(firstOfLastMonth.getFullYear(), firstOfLastMonth.getMonth(), i + 1)
      return {
        key: localDateKey(d),
        label: `${MONTH_SHORT[d.getMonth()] ?? ''} ${d.getDate()}`,
      }
    })
    const keyFor = (d: Date) => localDateKey(d)
    return { buckets, keyFor }
  }

  const buckets = lastSixMonthBuckets(anchor).map(b => ({ key: b.key, label: b.label }))
  const keyFor = (d: Date) => `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}`
  return { buckets, keyFor }
}

/**
 * Builds a trend series matching the active dashboard time/year filter.
 */
export function buildScopedCountSeries<T>(
  items: T[],
  getDate: (item: T) => string | null | undefined,
  predicate?: (item: T) => boolean,
  options: SparklineScopeOptions = {},
): SparkPoint[] {
  const { buckets, keyFor } = scopeBucketsAndKey(options)
  const counts = new Map<string, number>(buckets.map(b => [b.key, 0]))

  for (const item of items) {
    if (predicate && !predicate(item)) continue
    const parsed = parseLocalDate(getDate(item))
    if (!parsed) continue
    const k = keyFor(parsed)
    if (counts.has(k)) {
      counts.set(k, (counts.get(k) ?? 0) + 1)
    }
  }

  return buckets.map((b, index) => ({
    index,
    label: b.label,
    value: counts.get(b.key) ?? 0,
  }))
}

export function buildContractSparklines(
  contracts: (Contract & { days: number })[],
  users: { createdAt?: string | null }[] = [],
  options: SparklineScopeOptions = {},
) {
  const isScopedWindow = (options.timeFilter && options.timeFilter !== 'all') || (options.selectedYear !== null && options.selectedYear !== undefined)
  const lifecycleDate = (c: Contract) => (isScopedWindow ? (c.startDate || c.createdAt) : (c.endDate || c.startDate))

  const totalSeries = buildScopedCountSeries(contracts, c => c.startDate || c.createdAt, undefined, options)
  const activeSeries = buildScopedCountSeries(contracts, c => c.startDate || c.createdAt, c => contractLifecycle(c) === 'active', options)
  const expiringSeries = buildScopedCountSeries(contracts, lifecycleDate, c => contractLifecycle(c) === 'expiring', options)
  const expiredSeries = buildScopedCountSeries(contracts, lifecycleDate, c => contractLifecycle(c) === 'expired', options)
  const employeeSeries = buildScopedCountSeries(users, u => u.createdAt, undefined, options)

  return {
    totalSeries,
    activeSeries,
    expiringSeries,
    expiredSeries,
    employeeSeries,
  }
}

export function buildRequestSparklines(
  requests: ContractRequest[],
  options: SparklineScopeOptions = {},
) {
  return {
    pendingSeries: buildScopedCountSeries(requests, r => r.requestDate, r => r.status === 'Pending' || r.status === 'Under Review', options),
    approvedSeries: buildScopedCountSeries(requests, r => r.requestDate, r => r.status === 'Approved', options),
  }
}

/**
 * Computes grouped bar buckets comparing newly added Partners vs Suppliers across Today / Week / Month / Year.
 */
export function buildPartnerAdditionSeries(
  partners: PartnerLike[],
  now = new Date(),
): PartnerAdditionBucket[] {
  const startToday = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 0, 0, 0, 0)
  const startWeek = new Date(startToday)
  startWeek.setDate(startWeek.getDate() - 6)
  const startMonth = new Date(now.getFullYear(), now.getMonth(), 1, 0, 0, 0, 0)
  const startYear = new Date(now.getFullYear(), 0, 1, 0, 0, 0, 0)
  const endNow = new Date(now.getFullYear(), now.getMonth(), now.getDate(), 23, 59, 59, 999)

  const ranges: { key: PartnerAdditionBucket['key']; label: string; from: Date }[] = [
    { key: 'today', label: 'Today', from: startToday },
    { key: 'week', label: 'This Week', from: startWeek },
    { key: 'month', label: 'This Month', from: startMonth },
    { key: 'year', label: 'This Year', from: startYear },
  ]

  return ranges.map(r => {
    let pCount = 0
    let sCount = 0
    for (const item of partners) {
      const parsed = parseLocalDate(item.createdAt)
      if (!parsed || parsed < r.from || parsed > endNow) continue
      if (item.type === 'Supplier') sCount++
      else pCount++
    }
    return {
      key: r.key,
      label: r.label,
      partners: pCount,
      suppliers: sCount,
    }
  })
}

export interface ManagerWorkloadBucket {
  category: string
  pending: number
  approved: number
  rejected: number
}

export function buildManagerWorkloadByCategory(contracts: Contract[]): ManagerWorkloadBucket[] {
  const map = new Map<string, ManagerWorkloadBucket>()

  for (const c of contracts) {
    const cat = (c.category || 'Other').trim() || 'Other'
    if (!map.has(cat)) {
      map.set(cat, { category: cat, pending: 0, approved: 0, rejected: 0 })
    }
    const bucket = map.get(cat)!
    if (c.approvalStatus === 'Approved') bucket.approved++
    else if (c.approvalStatus === 'Rejected') bucket.rejected++
    else bucket.pending++
  }

  return Array.from(map.values())
    .sort((a, b) => (b.pending + b.approved + b.rejected) - (a.pending + a.approved + a.rejected))
    .slice(0, 6)
}
