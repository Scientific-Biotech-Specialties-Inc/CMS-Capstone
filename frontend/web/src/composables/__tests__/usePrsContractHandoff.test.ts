import { beforeEach, describe, expect, it, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import {
  applyCatalogProductToForm,
  findFirstEmptyEquipmentRowIndex,
  findMatchingProductRowIndex,
  hydrateEquipmentRowWithProduct,
  isEquipmentRowEmpty,
  isRowMissingPrsDetails,
  readPrsContractLink,
  usePrsContractHandoff,
  type CatalogProduct,
  type EquipmentFormRow,
} from '../usePrsContractHandoff'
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
    expect('category' in (prefill?.primary ?? {})).toBe(false)
  })

  it('fills empty rows automatically and supports append or replace when rows are full', () => {
    const prodA: CatalogProduct = {
      id: 1,
      productId: 1,
      productName: 'AnaeroGen 2.5L',
      productCode: 'ITM-0101',
      serialNumber: 'SN-2026-0101',
      sbu: 4,
      sbuNumber: 'SBU-004',
      category: 'Anaerobic System',
      manufacturer: 'Oxoid',
      brand: 'Oxoid',
      model: 'AnaeroGen 2.5L',
      description: 'Anaerobic jar',
      isActive: true,
    }
    const prodB: CatalogProduct = {
      id: 2,
      productId: 2,
      productName: 'Sysmex XN-1000',
      productCode: 'ITM-0202',
      serialNumber: 'SN-2026-0202',
      sbu: 2,
      sbuNumber: 'SBU-002',
      category: 'Hematology',
      manufacturer: 'Sysmex',
      brand: 'Sysmex',
      model: 'XN-1000',
      description: 'Hematology analyzer',
      isActive: true,
    }

    const form = {
      productId: undefined as number | undefined,
      itemCode: '',
      sbuNumber: '',
      description: '',
      serialNo: '',
      equipmentItems: [{ equipmentName: '', brand: '', model: '' }] as EquipmentFormRow[],
    }

    expect(isEquipmentRowEmpty(form.equipmentItems[0])).toBe(true)
    expect(findFirstEmptyEquipmentRowIndex(form.equipmentItems)).toBe(0)

    applyCatalogProductToForm(form, prodA, 'fill-empty')
    expect(form.equipmentItems).toHaveLength(1)
    expect(form.equipmentItems[0]?.equipmentName).toBe('AnaeroGen 2.5L')
    expect(form.equipmentItems[0]?.itemCode).toBe('ITM-0101')
    expect(form.equipmentItems[0]?.sbuNumber).toBe('SBU-004')
    expect(form.equipmentItems[0]?.fromPrs).toBe(true)
    expect(form.equipmentItems[0]?.lockedFields).toContain('itemCode')
    expect(form.itemCode).toBe('ITM-0101')
    expect(findFirstEmptyEquipmentRowIndex(form.equipmentItems)).toBe(-1)

    // User adds a new empty row and picks another product -> fills row 1 without replacing row 0
    form.equipmentItems.push({ equipmentName: '', brand: '', model: '' })
    expect(findFirstEmptyEquipmentRowIndex(form.equipmentItems)).toBe(1)
    applyCatalogProductToForm(form, prodB, 'fill-empty')
    expect(form.equipmentItems).toHaveLength(2)
    expect(form.equipmentItems[0]?.equipmentName).toBe('AnaeroGen 2.5L')
    expect(form.equipmentItems[0]?.itemCode).toBe('ITM-0101')
    expect(form.equipmentItems[1]?.equipmentName).toBe('Sysmex XN-1000')
    expect(form.equipmentItems[1]?.itemCode).toBe('ITM-0202')
    expect(form.equipmentItems[1]?.sbuNumber).toBe('SBU-002')
    expect(form.itemCode).toBe('ITM-0101')

    // User picks a third product when all rows are full -> append creates row 2
    applyCatalogProductToForm(form, prodA, 'append')
    expect(form.equipmentItems).toHaveLength(3)
    expect(form.equipmentItems[2]?.equipmentName).toBe('AnaeroGen 2.5L')

    // Replacing first item updates row 0 and primary metadata cleanly
    applyCatalogProductToForm(form, prodB, 'replace-first')
    expect(form.equipmentItems[0]?.equipmentName).toBe('Sysmex XN-1000')
    expect(form.itemCode).toBe('ITM-0202')
  })

  it('detects and hydrates an incomplete matching row instead of opening a duplicate prompt', () => {
    const prodA: CatalogProduct = {
      id: 54,
      productId: 54,
      productName: 'ABD (Aibende) Lab Supplies',
      productCode: 'ITM-0054',
      serialNumber: 'SN-2026-0054',
      sbu: 6,
      sbuNumber: 'SBU-006',
      category: 'Lab Supplies',
      manufacturer: 'ABD',
      brand: 'ABD',
      model: 'Various',
      description: 'Clinical testing supplies',
      isActive: true,
    }
    const form = {
      productId: undefined as number | undefined,
      itemCode: '',
      sbuNumber: '',
      description: '',
      serialNo: '',
      equipmentItems: [
        { equipmentName: 'ABD (Aibende) Lab Supplies', brand: 'ABD', model: 'Various' },
      ] as EquipmentFormRow[],
    }

    const matchIdx = findMatchingProductRowIndex(form.equipmentItems, prodA)
    expect(matchIdx).toBe(0)
    expect(isRowMissingPrsDetails(form.equipmentItems[0]!)).toBe(true)

    hydrateEquipmentRowWithProduct(form, matchIdx, prodA)
    expect(form.equipmentItems[0]?.itemCode).toBe('ITM-0054')
    expect(form.equipmentItems[0]?.sbuNumber).toBe('SBU-006')
    expect(form.equipmentItems[0]?.fromPrs).toBe(true)
    expect(form.equipmentItems[0]?.lockedFields).toContain('itemCode')
    expect(isRowMissingPrsDetails(form.equipmentItems[0]!)).toBe(false)
  })
})
