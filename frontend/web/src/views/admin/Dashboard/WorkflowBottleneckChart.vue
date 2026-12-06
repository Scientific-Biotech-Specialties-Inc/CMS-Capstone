<script setup lang="ts">
import { BRAND_HEX } from '@/constants/theme'
import { computed } from 'vue'
import { GroupedBar } from '@unovis/ts'
import { VisXYContainer, VisGroupedBar, VisAxis, VisTooltip } from '@unovis/vue'
import type { Contract } from '@/types/contract'

const props = defineProps<{
  contracts: Contract[]
}>()

type StageItem = { stage: string; count: number; color: string }

const data = computed<StageItem[]>(() => {
  const counts: Record<string, number> = {
    Drafting: 0,
    'SBSI Review': 0,
    'Client Review': 0,
    'For Signing': 0,
    'Signed / Notarized': 0,
  }

  for (const c of props.contracts) {
    if (c.workflowStatus === 'Notarized PDF' || c.workflowStatus === 'Signed') {
      counts['Signed / Notarized']++
    } else if (c.workflowStatus === 'For Signing') {
      counts['For Signing']++
    } else if (c.workflowStatus === 'Client Review') {
      counts['Client Review']++
    } else if (c.workflowStatus === 'SBSI Review') {
      counts['SBSI Review']++
    } else {
      counts.Drafting++
    }
  }

  return [
    { stage: 'Drafting',           count: counts.Drafting,              color: 'rgba(0,0,0,0.35)' },
    { stage: 'SBSI Review',        count: counts['SBSI Review'],        color: '#F59E0B' },
    { stage: 'Client Review',      count: counts['Client Review'],      color: BRAND_HEX.blue },
    { stage: 'For Signing',        count: counts['For Signing'],        color: BRAND_HEX.navy },
    { stage: 'Signed / Notarized', count: counts['Signed / Notarized'], color: '#10B981' },
  ]
})

const total = computed(() => data.value.reduce((sum, d) => sum + d.count, 0))
const x = (_: StageItem, i: number) => i
const y = (d: StageItem) => d.count
const colors = (d: StageItem) => d.color

const yTickFormat = (i: number) => data.value[Math.round(i)]?.stage ?? ''

const barTriggers = {
  [GroupedBar.selectors.bar]: (raw: any) => {
    const d: StageItem = raw?.datum ?? raw
    const pct = total.value > 0 ? Math.round((d.count / total.value) * 100) : 0
    return `<div class="bg-white border border-black/10 rounded-lg shadow-lg px-3 py-2 text-xs">
      <p class="font-semibold text-black">${d.stage}</p>
      <p class="text-black/55 mt-0.5 tabular-nums">${d.count} contracts (${pct}%)</p>
    </div>`
  },
}
</script>

<template>
  <div class="bg-white rounded-lg border border-black/8 shadow-sm overflow-visible h-full">
    <div class="px-6 pt-5 pb-4 border-b border-black/5">
      <h3 class="text-sm font-semibold text-black">Workflow Stage Distribution</h3>
      <p class="text-xs text-black/40 mt-0.5">Live contract counts per workflow stage</p>
    </div>
    <div class="px-6 py-5 overflow-x-auto chart-hover-bars">
      <VisXYContainer
        :data="data"
        :height="200"
        :style="{
          '--vis-axis-tick-label-color': 'rgba(0,0,0,0.38)',
          '--vis-axis-domain-color': 'rgba(0,0,0,0.08)',
          '--vis-axis-tick-line-color': 'transparent',
          '--vis-axis-grid-color': 'rgba(0,0,0,0.04)',
          '--vis-font-family': 'inherit',
        }"
      >
        <VisGroupedBar :x="x" :y="y" :color="colors" orientation="horizontal" :bar-padding="0.25" :rounded-corners="3" />
        <VisAxis type="y" :tick-format="yTickFormat" :tick-values="data.map((_, i) => i)" />
        <VisAxis type="x" :tick-format="(v: number) => String(Math.round(v))" />
        <VisTooltip :triggers="barTriggers" />
      </VisXYContainer>
    </div>
  </div>
</template>

<style scoped>
.chart-hover-bars :deep(rect) {
  cursor: pointer;
  transition: opacity 0.15s ease;
}
.chart-hover-bars :deep(rect:hover) {
  opacity: 0.82;
}
</style>
