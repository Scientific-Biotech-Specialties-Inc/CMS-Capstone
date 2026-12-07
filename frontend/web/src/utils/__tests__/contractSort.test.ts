import { describe, expect, it } from 'vitest'
import {
  AMENDMENT_STATUS_HIERARCHY,
  APPROVAL_STATUS_HIERARCHY,
  EXECUTION_STATUS_HIERARCHY,
  MARGIN_STATUS_HIERARCHY,
  REQUEST_STATUS_HIERARCHY,
  sortByCreatedAt,
  sortContractsChronologically,
} from '../contractSort'
import type { ContractWithDays } from '@/types/contract'

function makeContract(partial: Partial<ContractWithDays>): ContractWithDays {
  return {
    id: 'CTR-1',
    businessPartner: 'Test Partner',
    category: 'Service Agreement',
    itemCode: 'ITM-1',
    description: 'Desc',
    serialNo: 'SN-1',
    region: 'Luzon',
    startDate: '2026-01-01',
    endDate: '2027-01-01',
    approvalStatus: 'Pending',
    workflowStatus: null,
    contractLink: '',
    createdBy: 'Alice',
    docs: [],
    days: 120,
    ...partial,
  }
}

describe('contractSort & status hierarchies', () => {
  it('sorts newly created contracts first on desc and oldest first on asc regardless of status', () => {
    const oldest = makeContract({
      id: 'CTR-001',
      contractDbId: 1,
      approvalStatus: 'Draft',
      createdAt: '2026-12-01T08:00:00Z',
    })
    const middle = makeContract({
      id: 'CTR-002',
      contractDbId: 2,
      approvalStatus: 'Rejected',
      createdAt: '2026-12-03T08:00:00Z',
    })
    const newest = makeContract({
      id: 'CTR-003',
      contractDbId: 3,
      approvalStatus: 'Approved',
      workflowStatus: 'SBSI Review',
      createdAt: '2026-12-07T08:00:00Z',
    })

    const desc = sortContractsChronologically([oldest, middle, newest], 'desc')
    expect(desc.map(c => c.id)).toEqual(['CTR-003', 'CTR-002', 'CTR-001'])

    const asc = sortContractsChronologically([oldest, middle, newest], 'asc')
    expect(asc.map(c => c.id)).toEqual(['CTR-001', 'CTR-002', 'CTR-003'])
  })

  it('orders generic CRUD records chronologically with numeric id tie-breaker', () => {
    const items = [
      { id: 10, createdAt: '2026-12-07T08:00:00Z' },
      { id: 12, createdAt: '2026-12-07T08:00:00Z' },
      { id: 5, createdAt: '2026-12-02T08:00:00Z' },
    ]

    expect(sortByCreatedAt(items, 'desc', x => x.createdAt, x => x.id).map(x => x.id)).toEqual([12, 10, 5])
    expect(sortByCreatedAt(items, 'asc', x => x.createdAt, x => x.id).map(x => x.id)).toEqual([5, 10, 12])
  })

  it('keeps workflow, approval, request, amendment, and margin status hierarchies in progression order', () => {
    expect([...EXECUTION_STATUS_HIERARCHY]).toEqual([
      'SBSI Review',
      'Client Review',
      'For Signing',
      'Signed',
      'Notarized PDF',
    ])
    expect([...APPROVAL_STATUS_HIERARCHY]).toEqual(['Draft', 'Pending', 'Approved', 'Rejected'])
    expect([...REQUEST_STATUS_HIERARCHY]).toEqual(['Pending', 'Under Review', 'Approved', 'Rejected'])
    expect([...AMENDMENT_STATUS_HIERARCHY]).toEqual(['Pending', 'Approved', 'Rejected'])
    expect([...MARGIN_STATUS_HIERARCHY]).toEqual(['Healthy', 'Watch', 'Over Budget', 'No Value Set'])
  })
})
