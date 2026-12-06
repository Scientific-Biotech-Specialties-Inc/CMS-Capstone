import { beforeEach, describe, expect, it, vi } from 'vitest'
import { useAmendmentStore } from '../useAmendmentStore'

const invalidateContractsMock = vi.fn()
const updateContractInCacheMock = vi.fn()

vi.mock('../useAuth', () => ({
  useAuth: () => ({
    state: {
      token: 'test-token',
      user: { id: 1, role: 'Manager' },
    },
  }),
}))

vi.mock('../useApiCache', () => ({
  useApiCache: () => ({
    state: {
      contracts: [
        {
          id: '108',
          contractCode: 'CTR-108',
          businessPartner: 'Partner A',
          category: 'Lease',
          itemCode: 'ITM-1',
          description: 'Desc',
          serialNo: 'SN-1',
          sbuNumber: 'SBU-1',
          region: 'Luzon',
          startDate: '2026-01-01',
          endDate: '2027-01-01',
          docs: [],
        },
      ],
    },
    invalidateContracts: invalidateContractsMock,
    updateContractInCache: updateContractInCacheMock,
  }),
}))

describe('useAmendmentStore version history sync', () => {
  beforeEach(() => {
    invalidateContractsMock.mockClear()
    updateContractInCacheMock.mockClear()
    useAmendmentStore().invalidateVersionHistory()
    vi.restoreAllMocks()
  })

  it('eagerly refreshes version history when approveAmendment succeeds', async () => {
    const store = useAmendmentStore()
    store.versionHistory.value['108'] = []
    store.versionHistory.value['CTR-108'] = []

    const fetchMock = vi.fn(async (input: RequestInfo | URL) => {
      const url = String(input)
      if (url.endsWith('/contract-amendments/AMD-001/status')) {
        return new Response(JSON.stringify({
          data: {
            id: 'AMD-001',
            contractId: '108',
            businessPartner: 'Partner A',
            category: 'Lease',
            itemCode: 'ITM-1',
            description: 'Updated Desc',
            serialNo: 'SN-1',
            sbuNumber: 'SBU-1',
            region: 'Luzon',
            startDate: '2026-01-01',
            endDate: '2027-01-01',
            reason: 'Attach PDF',
            status: 'Approved',
            requestDate: '2026-12-01',
            version: 2,
            createdBy: 'Sales',
            approvedBy: 'Manager',
            docs: [{ id: 'doc-9', name: 'attached.pdf', type: 'pdf', size: 120 }],
          },
        }), { status: 200, headers: { 'Content-Type': 'application/json' } })
      }
      if (url.endsWith('/contracts/108/versions')) {
        return new Response(JSON.stringify({
          data: [
            {
              version: 1,
              businessPartner: 'Partner A',
              category: 'Lease',
              itemCode: 'ITM-1',
              description: 'Desc',
              serialNo: 'SN-1',
              sbuNumber: 'SBU-1',
              region: 'Luzon',
              startDate: '2026-01-01',
              endDate: '2027-01-01',
              reason: 'Attach PDF',
              amendedBy: 'Sales',
              approvedBy: 'Manager',
              approvedDate: '2026-12-01',
              docs: [],
            },
          ],
        }), { status: 200, headers: { 'Content-Type': 'application/json' } })
      }
      return new Response('{}', { status: 404 })
    })
    vi.stubGlobal('fetch', fetchMock)

    const ok = await store.approveAmendment('AMD-001')
    expect(ok).toBe(true)
    expect(invalidateContractsMock).toHaveBeenCalledTimes(1)
    expect(store.versionHistory.value['CTR-108']).toBeUndefined()
    expect(store.versionHistory.value['108']).toHaveLength(1)
    expect(store.getContractActiveVersion('108')).toBe(2)
    expect(store.loadingVersionHistory.value['108']).toBe(false)
  })
})
