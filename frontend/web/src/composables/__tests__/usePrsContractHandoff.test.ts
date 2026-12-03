import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import { readPrsContractLink, usePrsContractHandoff } from '../usePrsContractHandoff'
import ProductCatalogSelect from '@/components/shared/ProductCatalogSelect.vue'

vi.mock('../useAuth', () => ({
  useAuth: () => ({
    state: {
      token: 'test-token',
    },
  }),
}))

describe('PRS catalog sync error handling', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
  })

  it('sets catalogError when synced PRS products endpoint returns 503 or disconnects', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response('Service Unavailable', { status: 503 })))

    const { fetchCatalogProducts, catalogError } = usePrsContractHandoff()
    const items = await fetchCatalogProducts()

    expect(items).toEqual([])
    expect(catalogError.value).toContain('unavailable')
  })

  it('renders an inline fallback notice and retries in ProductCatalogSelect when PRS sync fails', async () => {
    const fetchMock = vi.fn()
      .mockRejectedValueOnce(new Error('ECONNREFUSED'))
      .mockResolvedValueOnce(new Response(JSON.stringify({
        data: [
          {
            product_id: 12,
            product_name: 'Sysmex Analyzer',
            product_code: 'ITM-0012',
            sbu_number: 'SBU-001',
          },
        ],
      }), { status: 200, headers: { 'Content-Type': 'application/json' } }))

    vi.stubGlobal('fetch', fetchMock)

    const wrapper = mount(ProductCatalogSelect)
    await flushPromises()

    expect(wrapper.get('[role="status"]').text()).toContain('unreachable')

    const retryBtn = wrapper.findAll('button').find(b => b.text().includes('Retry'))
    expect(retryBtn).toBeDefined()
    await retryBtn!.trigger('click')
    await flushPromises()

    expect(wrapper.find('[role="status"]').exists()).toBe(false)
    expect(fetchMock).toHaveBeenCalledTimes(2)
  })

  it('parses multi-product PRS link query parameters and prefills equipmentItems', async () => {
    const parsed = readPrsContractLink({
      prs_activity_id: '15',
      product_ids: '12, 14,12',
      bp_name: "St. Luke's Medical Center",
    })
    expect(parsed.productIds).toEqual([12, 14])
    expect(parsed.productId).toBe(12)

    vi.stubGlobal('fetch', vi.fn(async (input: RequestInfo | URL) => {
      const id = String(input).endsWith('/14') ? 14 : 12
      return new Response(JSON.stringify({
        data: {
          product_id: id,
          product_name: id === 12 ? 'Analyzer A' : 'Analyzer B',
          product_code: `ITM-00${id}`,
          sbu_number: 'SBU-001',
          brand: 'Mindray',
          model: `M-${id}`,
        },
      }), { status: 200, headers: { 'Content-Type': 'application/json' } })
    }))

    const { fetchPrsPrefill } = usePrsContractHandoff()
    const prefill = await fetchPrsPrefill(parsed.productIds)
    expect(prefill?.equipmentItems).toHaveLength(2)
    expect(prefill?.equipmentItems[0]?.equipmentName).toBe('Analyzer A')
    expect(prefill?.equipmentItems[1]?.equipmentName).toBe('Analyzer B')
  })
})
