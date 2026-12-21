import { describe, expect, it, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import { defineComponent, h } from 'vue'
import KpiSparklineCard from '../KpiSparklineCard.vue'
import { computeStatDelta } from '@/utils/statDelta'

vi.mock('@unovis/vue', () => {
  const stub = (testId: string) =>
    defineComponent({
      render() {
        return h('div', { 'data-testid': testId }, this.$slots.default?.())
      },
    })
  return {
    VisXYContainer: stub('sparkline-xy'),
    VisArea: stub('sparkline-area'),
    VisLine: stub('sparkline-line'),
    VisTooltip: stub('sparkline-tooltip'),
    VisCrosshair: stub('sparkline-crosshair'),
  }
})

describe('KpiSparklineCard', () => {
  it('renders label, headline count, delta pill, subtitle, and sparkline container', () => {
    const wrapper = mount(KpiSparklineCard, {
      props: {
        label: 'Total Contracts',
        value: 42,
        subtitle: 'All Time',
        delta: computeStatDelta(42, 35),
        series: [
          { index: 0, label: 'Jul', value: 4 },
          { index: 1, label: 'Aug', value: 7 },
          { index: 2, label: 'Sep', value: 11 },
        ],
      },
    })

    expect(wrapper.text()).toContain('Total Contracts')
    expect(wrapper.text()).toContain('42')
    expect(wrapper.text()).toContain('All Time')
    expect(wrapper.text()).toContain('+20.0%')
    expect(wrapper.find('[data-testid="sparkline-xy"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="sparkline-tooltip"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="sparkline-crosshair"]').exists()).toBe(true)
  })
})
