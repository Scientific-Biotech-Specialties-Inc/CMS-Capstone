import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { createRouter, createMemoryHistory } from 'vue-router'
import { ref } from 'vue'
import ContractMarginsTab from '../ContractMarginsTab.vue'
import type { ContractMarginItem, ContractMarginsResponse } from '@/types/analytics'

function makeContract(overrides: Partial<ContractMarginItem> & { contractId: number }): ContractMarginItem {
  return {
    contractCode: `CTR-${overrides.contractId}`,
    clientName: `Client ${overrides.contractId}`,
    category: 'Service Agreement',
    totalContractValue: 100000,
    actualExpenses: 10000,
    expenseBreakdown: { travel: 5000, spareParts: 5000, fieldService: 0, other: 0 },
    burnRatePct: 10,
    trueNetMargin: 90000,
    marginPct: 90,
    approvalStatus: 'Approved',
    workflowStatus: 'SBSI Review',
    createdAt: '2026-06-01T00:00:00Z',
    startDate: '2026-01-01',
    endDate: '2027-01-01',
    ...overrides,
  }
}

const mockResponse = ref<ContractMarginsResponse>({
  sermsConnected: true,
  summary: {
    contractsCount: 2,
    totalContractValue: 300000,
    totalExpenses: 20000,
    totalNetMargin: 280000,
  },
  contracts: [
    makeContract({ contractId: 1, approvalStatus: 'Pending', totalContractValue: null, burnRatePct: null, trueNetMargin: null, marginPct: null, createdAt: '2026-12-01T00:00:00Z' }),
    makeContract({ contractId: 2, approvalStatus: 'Approved', totalContractValue: null, burnRatePct: null, trueNetMargin: null, marginPct: null, createdAt: '2026-12-02T00:00:00Z' }),
    makeContract({ contractId: 3, approvalStatus: 'Pending', totalContractValue: 250000, createdAt: '2026-12-03T00:00:00Z' }),
    makeContract({ contractId: 4, approvalStatus: 'Approved', workflowStatus: 'SBSI Review', totalContractValue: 150000, createdAt: '2026-12-04T00:00:00Z' }),
    makeContract({ contractId: 5, approvalStatus: 'Approved', workflowStatus: 'Notarized PDF', totalContractValue: 150000, createdAt: '2026-12-01T00:00:00Z' }),
  ],
})

vi.mock('@/composables/useAnalytics', () => ({
  useAnalytics: () => ({
    contractMargins: mockResponse,
    loadingContractMargins: ref(false),
    error: ref(null),
    fetchContractMargins: vi.fn(),
  }),
}))

vi.mock('@/composables/useRealtimeSync', () => ({
  onDomainSync: vi.fn(),
}))

async function mountTab(initialQuery = '/') {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [{ path: '/', component: ContractMarginsTab }],
  })
  await router.push(initialQuery)
  await router.isReady()
  return mount(ContractMarginsTab, { global: { plugins: [router] } })
}

describe('ContractMarginsTab', () => {
  it('orders rows by approval/value priority with Signed/Notarized PDF first in Approved+Value', async () => {
    const wrapper = await mountTab()
    const codes = wrapper.findAll('tbody tr').map(tr => tr.find('p').text())
    expect(codes).toEqual(['CTR-5', 'CTR-4', 'CTR-3', 'CTR-2', 'CTR-1'])
  })

  it('filters by approval status and value presence', async () => {
    const wrapper = await mountTab()
    await wrapper.find('select[aria-label="Filter by approval status"]').setValue('Pending')
    expect(wrapper.findAll('tbody tr').map(tr => tr.find('p').text())).toEqual(['CTR-3', 'CTR-1'])

    await wrapper.find('select[aria-label="Filter by contract value"]').setValue('with_value')
    expect(wrapper.findAll('tbody tr').map(tr => tr.find('p').text())).toEqual(['CTR-3'])
  })

  it('paginates at 10 rows per page and displays range label', async () => {
    const many = Array.from({ length: 12 }, (_, idx) =>
      makeContract({ contractId: idx + 1, createdAt: `2026-06-${String(idx + 1).padStart(2, '0')}T00:00:00Z` }),
    )
    mockResponse.value = {
      ...mockResponse.value,
      contracts: many,
    }
    const wrapper = await mountTab()
    expect(wrapper.text()).toContain('Showing 1–10 of 12 contracts')
    expect(wrapper.findAll('tbody tr')).toHaveLength(10)

    const page2Btn = wrapper.findAll('button').find(b => b.text().trim() === '2')
    expect(page2Btn).toBeTruthy()
    await page2Btn!.trigger('click')
    expect(wrapper.text()).toContain('Showing 11–12 of 12 contracts')
    expect(wrapper.findAll('tbody tr')).toHaveLength(2)
  })
})
