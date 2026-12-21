<script setup lang="ts">
import { BRAND_HEX } from '@/constants/theme'
import { computed } from 'vue'
import { VisXYContainer, VisGroupedBar, VisAxis, VisTooltip, VisCrosshair } from '@unovis/vue'
import { buildManagerWorkloadByCategory, type ManagerWorkloadBucket } from '@/utils/dashboardSeries'
import type { Contract } from '@/types/contract'

const props = defineProps<{
  contracts: Contract[]
}>()

const data = computed<ManagerWorkloadBucket[]>(() => buildManagerWorkloadByCategory(props.contracts))

const x = (_: ManagerWorkloadBucket, i: number) => i
const y = [
  (d: ManagerWorkloadBucket) => d.pending,
  (d: ManagerWorkloadBucket) => d.approved,
  (d: ManagerWorkloadBucket) => d.rejected,
]
const colors = ['#F59E0B', '#10B981', '#EF4444']

const xTickFormat = (i: number) => {
  const cat = data.value[Math.round(i)]?.category ?? ''
  return cat.length > 14 ? `${cat.slice(0, 12)}…` : cat
}

const yTickValues = computed(() => {
  const maxVal = Math.max(...data.value.map(d => Math.max(d.pending, d.approved, d.rejected)), 0)
  if (maxVal === 0) return [0]
  if (maxVal <= 5) return Array.from({ length: maxVal + 1 }, (_, i) => i)
  const step = Math.ceil(maxVal / 5)
  const ticks: number[] = []
  for (let v = 0; v <= maxVal; v += step) ticks.push(v)
  if (ticks[ticks.length - 1] < maxVal) ticks.push(maxVal)
  return ticks
})

const tooltipTemplate = (d: ManagerWorkloadBucket) =>
  `<div class="bg-white border border-black/10 rounded-lg shadow-lg px-3 py-2 text-xs">
    <p class="font-semibold text-black">${d.category}</p>
    <p class="text-amber-600 mt-0.5 tabular-nums">Pending: ${d.pending}</p>
    <p class="text-emerald-600 tabular-nums">Approved: ${d.approved}</p>
    <p class="text-red-500 tabular-nums">Rejected: ${d.rejected}</p>
  </div>`
</script>

<template>
  <div class="bg-white rounded-lg border border-black/8 shadow-sm overflow-visible">
    <div class="px-6 pt-5 pb-4 border-b border-black/5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-3">
      <div>
        <h3 class="text-sm font-semibold text-black">Approval Workload by Category</h3>
        <p class="text-xs text-black/40 mt-0.5">Pending vs Approved vs Rejected contracts per category</p>
      </div>
      <div class="flex items-center gap-3 text-xs text-black/55">
        <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-sm bg-[#F59E0B]" />Pending</span>
        <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-sm bg-[#10B981]" />Approved</span>
        <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-sm bg-[#EF4444]" />Rejected</span>
      </div>
    </div>
    <div v-if="data.length === 0" class="px-6 py-10 text-center text-xs text-black/35">
      No categorized contracts yet.
    </div>
    <div v-else class="px-6 py-5 overflow-x-auto chart-hover-bars">
      <VisXYContainer
        :data="data"
        :height="210"
        :style="{
          '--vis-axis-tick-label-color': 'rgba(0,0,0,0.38)',
          '--vis-axis-domain-color': 'rgba(0,0,0,0.08)',
          '--vis-axis-tick-line-color': 'transparent',
          '--vis-axis-grid-color': 'rgba(0,0,0,0.04)',
          '--vis-font-family': 'inherit',
        }"
      >
        <VisGroupedBar :x="x" :y="y" :color="colors" :bar-padding="0.2" :group-padding="0.25" :rounded-corners="3" />
        <VisAxis type="x" :tick-format="xTickFormat" :tickValues="data.map((_, i) => i)" />
        <VisAxis type="y" :tickValues="yTickValues" :tickFormat="(v: number) => String(Math.round(v))" />
        <VisTooltip :horizontal-shift="16" />
        <VisCrosshair :template="tooltipTemplate" :color="BRAND_HEX.blue" />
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
