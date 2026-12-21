import { describe, expect, it, vi, beforeEach } from 'vitest'
import { useContractGenerator } from '../useContractGenerator'

vi.mock('../useAuth', () => ({
  useAuth: () => ({ state: { token: 'mock-token' } }),
}))

const baseParams = {
  businessPartner: 'Partner Hospital',
  category: 'Partnership Agreement',
  itemCode: 'MOU-001',
  description: 'Joint diagnostics pilot MOU',
  serialNo: 'MOU-2026-001',
  sbuNumber: 'SBU-001',
  region: 'Luzon',
  startDate: '2026-01-01',
  endDate: '2026-12-31',
}

describe('useContractGenerator', () => {
  beforeEach(() => {
    vi.restoreAllMocks()
  })

  it('requires a positive numeric contractValue when noMonetaryValue is false', async () => {
    const { generate } = useContractGenerator()
    await expect(generate({ ...baseParams, contractValue: '', noMonetaryValue: false }))
      .rejects.toThrow(/positive numeric Contract Value/i)
  })

  it('allows generating non-monetary MOU contracts with null contract_value', async () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValueOnce({
      ok: true,
      status: 200,
      json: async () => ({
        status: 'success',
        source: 'template_engine',
        data: {
          title: 'STRATEGIC PARTNERSHIP - Partner Hospital',
          summary: 'Non-monetary MOU',
          html_content: '<p>No fixed monetary value (MOU / Rate Card basis — no monetary consideration specified)</p>',
        },
      }),
    } as Response)

    const { generate } = useContractGenerator()
    const res = await generate({ ...baseParams, contractValue: '', noMonetaryValue: true })

    expect(fetchSpy).toHaveBeenCalledTimes(1)
    const body = JSON.parse(String((fetchSpy.mock.calls[0]?.[1] as RequestInit).body))
    expect(body.no_monetary_value).toBe(true)
    expect(body.contract_value).toBeNull()
    expect(body.contract_amount).toContain('No fixed monetary value')
    expect(res.no_monetary_value).toBe(true)
    expect(res.contract_value).toBeNull()
  })

  it('renders non-monetary wording in client fallback instead of PHP 0.00', async () => {
    vi.spyOn(globalThis, 'fetch').mockRejectedValueOnce(new Error('offline'))

    const { generate } = useContractGenerator()
    const res = await generate({ ...baseParams, contractValue: '', noMonetaryValue: true })

    expect(res.source).toBe('client_fallback')
    expect(res.html_content).toContain('No fixed monetary value (MOU / Rate Card basis')
    expect(res.html_content).not.toContain('PHP 0.00')
  })
})
