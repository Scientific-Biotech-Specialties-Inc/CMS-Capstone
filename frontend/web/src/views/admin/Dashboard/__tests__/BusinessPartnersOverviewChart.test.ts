import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import BusinessPartnersOverviewChart from '../BusinessPartnersOverviewChart.vue'
import { buildPartnerAdditionSeries } from '@/utils/dashboardSeries'
import { localDateKey } from '@/composables/useTimeFilter'

vi.mock('@unovis/vue', () => {
  const stub = (testId: string) =>
    defineComponent({
      render() {
        return h('div', { 'data-testid': testId }, this.$slots.default?.())
      },
    })
  return {
    VisSingleContainer: stub('donut-container'),
    VisDonut: stub('donut-chart'),
    VisXYContainer: stub('xy-container'),
    VisGroupedBar: stub('grouped-bar'),
    VisAxis: stub('chart-axis'),
    VisTooltip: stub('chart-tooltip'),
    VisCrosshair: stub('chart-crosshair'),
  }
})

describe('BusinessPartnersOverviewChart & partner series', () => {
  it('groups newly added Partners vs Suppliers across Today, This Week, This Month, and This Year', () => {
    const now = new Date('2026-12-07T10:00:00')
    const series = buildPartnerAdditionSeries(
      [
        { type: 'Partner', createdAt: '2026-12-07' },
        { type: 'Supplier', createdAt: '2026-12-05' },
        { type: 'Partner', createdAt: '2026-12-01' },
        { type: 'Supplier', createdAt: '2026-08-10' },
      ],
      now,
    )

    expect(series.find(b => b.key === 'today')).toEqual({ key: 'today', label: 'Today', partners: 1, suppliers: 0 })
    expect(series.find(b => b.key === 'week')).toEqual({ key: 'week', label: 'This Week', partners: 2, suppliers: 1 })
    expect(series.find(b => b.key === 'month')).toEqual({ key: 'month', label: 'This Month', partners: 2, suppliers: 1 })
    expect(series.find(b => b.key === 'year')).toEqual({ key: 'year', label: 'This Year', partners: 2, suppliers: 2 })
  })

  it('renders interactive donut and Partners vs Suppliers grouped bar graph', () => {
    const todayIso = localDateKey(new Date())
    const wrapper = mount(BusinessPartnersOverviewChart, {
      props: {
        timeFilter: 'week',
        partners: [
          { id: '1', name: 'MedCore Inc.', region: 'Luzon', status: 'Active', type: 'Partner', createdAt: todayIso },
          { id: '2', name: 'BioSupply Corp.', region: 'Visayas', status: 'Inactive', type: 'Supplier', createdAt: todayIso },
        ],
      },
    })

    expect(wrapper.text()).toContain('Partners (1)')
    expect(wrapper.text()).toContain('Suppliers (1)')
    expect(wrapper.text()).toContain('New Partners vs Suppliers Added')
    expect(wrapper.find('[data-testid="donut-container"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="partner-additions-chart"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="chart-tooltip"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="chart-crosshair"]').exists()).toBe(true)
  })
})
