<script setup lang="ts">
import { BRAND_HEX } from '@/constants/theme'
import { computed } from 'vue'
import { Donut } from '@unovis/ts'
import { VisSingleContainer, VisDonut, VisXYContainer, VisGroupedBar, VisAxis, VisTooltip, VisCrosshair } from '@unovis/vue'
import type { TimeFilterOption } from '@/composables/useTimeFilter'
import { buildPartnerAdditionSeries, type PartnerAdditionBucket } from '@/utils/dashboardSeries'

interface PartnerItem {
  id: string
  name: string
  region: string
  status: string
  type: 'Partner' | 'Supplier'
  createdAt: string | null
}

const props = defineProps<{
  partners: PartnerItem[]
  timeFilter?: TimeFilterOption
}>()

// ── Status breakdown (pie/donut) ─────────────────────────────────────
type StatusItem = { label: string; value: number; color: string }

const statusData = computed<StatusItem[]>(() => {
  const active = props.partners.filter(p => p.status === 'Active').length
  const inactive = props.partners.filter(p => p.status === 'Inactive').length
  const suspended = props.partners.filter(p => p.status === 'Suspended').length

  return [
    { label: 'Active',    value: active,    color: BRAND_HEX.blue },
    { label: 'Inactive',  value: inactive,  color: BRAND_HEX.navy },
    { label: 'Suspended', value: suspended, color: BRAND_HEX.dark },
  ]
})

const total = computed(() => props.partners.length)
const partnersCount = computed(() => props.partners.filter(p => p.type === 'Partner').length)
const suppliersCount = computed(() => props.partners.filter(p => p.type === 'Supplier').length)

const value = (d: StatusItem) => d.value
const color = (d: StatusItem) => d.color

const donutTriggers = {
  [Donut.selectors.segment]: (raw: any) => {
    const d: StatusItem = raw?.data ?? raw
    const pct = total.value > 0 ? Math.round((d.value / total.value) * 100) : 0
    return `<div class="bg-white border border-black/10 rounded-lg shadow-lg px-3 py-2 text-xs">
      <p class="font-semibold text-black">${d.label}</p>
      <p class="text-black/55 mt-0.5 tabular-nums">${d.value} records (${pct}%)</p>
    </div>`
  },
}

// ── New additions grouped bar chart (Partners vs Suppliers) ──────────
const hasCreatedAtData = computed(() => props.partners.some(p => !!p.createdAt))
const additionSeries = computed<PartnerAdditionBucket[]>(() => buildPartnerAdditionSeries(props.partners))

const xBar = (_: PartnerAdditionBucket, i: number) => i
const yBar = [(d: PartnerAdditionBucket) => d.partners, (d: PartnerAdditionBucket) => d.suppliers]
const barColors = [BRAND_HEX.navy, BRAND_HEX.blue]
const xTickFormat = (i: number) => additionSeries.value[Math.round(i)]?.label ?? ''

const yTickValues = computed(() => {
  const maxVal = Math.max(...additionSeries.value.map(d => Math.max(d.partners, d.suppliers)), 0)
  if (maxVal === 0) return [0, 1]
  if (maxVal <= 5) return Array.from({ length: maxVal + 1 }, (_, i) => i)
  const step = Math.ceil(maxVal / 5)
  const ticks: number[] = []
  for (let v = 0; v <= maxVal; v += step) ticks.push(v)
  if (ticks[ticks.length - 1] < maxVal) ticks.push(maxVal)
  return ticks
})

const additionTooltip = (d: PartnerAdditionBucket) =>
  `<div class="bg-white border border-black/10 rounded-lg shadow-lg px-3 py-2 text-xs">
    <p class="font-semibold text-black">${d.label}</p>
    <p class="text-brand-navy mt-0.5 tabular-nums">Partners: ${d.partners}</p>
    <p class="text-brand-blue tabular-nums">Suppliers: ${d.suppliers}</p>
  </div>`
</script>

<template>
  <div class="bg-white rounded-lg border border-black/8 shadow-sm overflow-visible">
    <div class="px-6 pt-5 pb-4 border-b border-black/5 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
      <div>
        <h3 class="text-sm font-semibold text-black">Business Partners &amp; Suppliers</h3>
        <p class="text-xs text-black/40 mt-0.5">Interactive status distribution and new additions by window</p>
      </div>
      <div class="flex items-center gap-3 text-xs text-black/50">
        <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-sm bg-brand-navy" />Partners ({{ partnersCount }})</span>
        <span class="inline-flex items-center gap-1.5"><span class="w-2.5 h-2.5 rounded-sm bg-brand-blue" />Suppliers ({{ suppliersCount }})</span>
      </div>
    </div>

    <div class="grid grid-cols-1 xl:grid-cols-5 gap-6 p-6">

      <!-- Status donut chart with hover tooltip -->
      <div class="xl:col-span-2 flex flex-col items-center gap-5">
        <div class="relative w-40 h-40 shrink-0 chart-hover-slices">
          <VisSingleContainer :data="statusData" :height="160" :width="160">
            <VisDonut :value="value" :color="color" :arc-width="32" />
            <VisTooltip :triggers="donutTriggers" />
          </VisSingleContainer>
          <div class="absolute inset-0 flex flex-col items-center justify-center pointer-events-none">
            <p class="text-2xl font-bold text-black tabular-nums leading-none">{{ total }}</p>
            <p class="text-[11px] text-black/35 mt-0.5">total</p>
          </div>
        </div>

        <div class="w-full space-y-2">
          <div v-for="item in statusData" :key="item.label" class="flex items-center justify-between">
            <div class="flex items-center gap-2">
              <div class="w-2.5 h-2.5 rounded-full shrink-0" :style="{ backgroundColor: item.color }" />
              <span class="text-xs text-black/60">{{ item.label }}</span>
            </div>
            <div class="flex items-center gap-2">
              <span class="text-xs font-semibold text-black tabular-nums">{{ item.value }}</span>
              <span class="text-[10px] text-black/30 w-6 text-right tabular-nums">
                {{ total > 0 ? Math.round(item.value / total * 100) : 0 }}%
              </span>
            </div>
          </div>
        </div>
      </div>

      <!-- Newly added over time: grouped bar graph -->
      <div class="xl:col-span-3 flex flex-col">
        <div class="flex items-center justify-between gap-2 mb-3">
          <p class="text-xs font-semibold text-black/45 uppercase tracking-wide">New Partners vs Suppliers Added</p>
          <span
            v-if="timeFilter && timeFilter !== 'all'"
            class="text-[11px] font-medium px-2 py-0.5 rounded bg-brand-navy/8 text-brand-navy"
          >
            Focus: {{ timeFilter === 'today' ? 'Today' : timeFilter === 'week' ? 'This Week' : 'This Month' }}
          </span>
        </div>

        <div v-if="!hasCreatedAtData" class="flex-1 flex items-center justify-center text-center text-xs text-black/35 px-4 py-12 border border-dashed border-black/10 rounded-lg">
          Date-added data isn't available from the system yet, so addition trends can't be plotted.
        </div>
        <div v-else class="flex-1 overflow-x-auto chart-hover-bars" data-testid="partner-additions-chart">
          <VisXYContainer
            :data="additionSeries"
            :height="210"
            :style="{
              '--vis-axis-tick-label-color': 'rgba(0,0,0,0.4)',
              '--vis-axis-domain-color': 'rgba(0,0,0,0.08)',
              '--vis-axis-tick-line-color': 'transparent',
              '--vis-axis-grid-color': 'rgba(0,0,0,0.04)',
              '--vis-font-family': 'inherit',
            }"
          >
            <VisGroupedBar :x="xBar" :y="yBar" :color="barColors" :bar-padding="0.22" :group-padding="0.25" :rounded-corners="3" />
            <VisAxis type="x" :tick-format="xTickFormat" :tickValues="additionSeries.map((_, i) => i)" />
            <VisAxis type="y" :tickValues="yTickValues" :tickFormat="(v: number) => String(Math.round(v))" />
            <VisTooltip :horizontal-shift="16" />
            <VisCrosshair :template="additionTooltip" :color="BRAND_HEX.blue" />
          </VisXYContainer>
        </div>
      </div>

    </div>
  </div>
</template>

<style scoped>
.chart-hover-slices :deep(path),
.chart-hover-bars :deep(rect) {
  cursor: pointer;
  transition: opacity 0.15s ease;
}
.chart-hover-slices :deep(path:hover),
.chart-hover-bars :deep(rect:hover) {
  opacity: 0.82;
}
</style>
