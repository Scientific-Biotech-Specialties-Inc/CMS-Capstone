import { describe, expect, it } from 'vitest'
import { buildContractSparklines, buildRequestSparklines } from '../dashboardSeries'
import type { Contract } from '@/types/contract'
import type { ContractRequest } from '@/types/contractRequest'

function makeContract(overrides: Partial<Contract> & { days: number }): Contract & { days: number } {
  return {
    id: 'CTR-1',
    businessPartner: 'Test Partner',
    category: 'Service Agreement',
    itemCode: 'ITM-1',
    description: 'Service Agreement',
    serialNo: 'SN-1',
    region: 'Luzon',
    startDate: '2026-12-07',
    endDate: '2027-12-07',
    createdAt: '2026-12-07T08:00:00Z',
    approvalStatus: 'Approved',
    workflowStatus: null,
    contractLink: '',
    createdBy: 'Alice',
    docs: [],
    ...overrides,
  }
}

function makeRequest(overrides: Partial<ContractRequest>): ContractRequest {
  return {
    id: 'REQ-1',
    businessPartner: 'Hospital',
    category: 'Supply Contract',
    description: 'Supply Request',
    region: 'Visayas',
    requestDate: '2025-03-14',
    startDate: '2025-04-01',
    endDate: '2026-04-01',
    status: 'Pending',
    notes: '',
    rejectionReason: '',
    contractLink: '',
    createdBy: 'Bob',
    docs: [],
    itemCode: 'ITM-9',
    serialNo: 'SN-9',
    ...overrides,
  }
}

describe('dashboardSeries filter scoping', () => {
  const anchor = new Date(2026, 11, 7, 10, 0, 0) // Dec 7, 2026

  it('produces flat zero series when scoped contracts are empty for Today / Week / Month / Year filters', () => {
    const todaySeries = buildContractSparklines([], [], { timeFilter: 'today', anchor })
    expect(todaySeries.totalSeries).toHaveLength(6)
    expect(todaySeries.totalSeries.every(p => p.value === 0)).toBe(true)
    expect(todaySeries.expiringSeries.every(p => p.value === 0)).toBe(true)
    expect(todaySeries.expiredSeries.every(p => p.value === 0)).toBe(true)

    const yearSeries = buildContractSparklines([], [], { timeFilter: 'all', selectedYear: 2025, anchor })
    expect(yearSeries.totalSeries).toHaveLength(12)
    expect(yearSeries.totalSeries.map(p => p.label)).toEqual([
      'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec',
    ])
    expect(yearSeries.totalSeries.every(p => p.value === 0)).toBe(true)
  })

  it('buckets filtered contracts by weekday when week filter is active', () => {
    const mondayContract = makeContract({ id: 'CTR-MON', startDate: '2026-12-07', days: 365 })
    const series = buildContractSparklines([mondayContract], [], { timeFilter: 'week', anchor })

    expect(series.totalSeries).toHaveLength(7)
    expect(series.totalSeries[0]).toMatchObject({ label: 'Mon', value: 1 })
    expect(series.totalSeries.slice(1).every(p => p.value === 0)).toBe(true)
  })

  it('scopes request sparklines to selectedYear months', () => {
    const req = makeRequest({ id: 'REQ-1', requestDate: '2025-03-14', status: 'Pending' })
    const res = buildRequestSparklines([req], { timeFilter: 'all', selectedYear: 2025, anchor })
    expect(res.pendingSeries).toHaveLength(12)
    expect(res.pendingSeries[2]).toMatchObject({ label: 'Mar', value: 1 })
    expect(res.approvedSeries.every(p => p.value === 0)).toBe(true)
  })
})
