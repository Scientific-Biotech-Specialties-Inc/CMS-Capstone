<script setup lang="ts">
import { BRAND_HEX } from '@/constants/theme'
import { computed } from 'vue'
import { VisXYContainer, VisArea, VisLine, VisTooltip, VisCrosshair } from '@unovis/vue'
import type { StatDelta } from '@/utils/statDelta'
import type { SparkPoint } from '@/utils/dashboardSeries'
import StatDeltaPill from '@/components/shared/StatDeltaPill.vue'

const props = withDefaults(defineProps<{
  label: string
  value: string | number
  subtitle?: string
  delta?: StatDelta
  series: SparkPoint[]
  color?: string
  unitLabel?: string
}>(), {
  color: BRAND_HEX.blue,
  unitLabel: 'records',
})

const chartSeries = computed<SparkPoint[]>(() =>
  props.series.length > 0
    ? props.series
    : [
        { index: 0, label: '—', value: 0 },
        { index: 1, label: 'Now', value: Number(props.value) || 0 },
      ],
)

const x = (_: SparkPoint, i: number) => i
const y = (d: SparkPoint) => d.value
const yMax = computed(() => Math.max(1, ...chartSeries.value.map(d => d.value)))
const areaColor = computed(() => `${props.color}22`)

const tooltipTemplate = (d: SparkPoint) =>
  `<div class="bg-white border border-black/10 rounded-lg shadow-lg px-2.5 py-1.5 text-xs">
    <p class="font-semibold text-black">${d.label}</p>
    <p class="text-black/55 mt-0.5 tabular-nums">${d.value} ${props.unitLabel}</p>
  </div>`
</script>

<template>
  <div class="bg-white rounded-lg border border-black/8 px-5 pt-4 pb-3 shadow-sm hover:border-brand-blue/40 hover:shadow-md transition-all">
    <div class="flex items-start justify-between gap-2 mb-1">
      <p class="text-xs font-medium text-black/45 uppercase tracking-wide">{{ label }}</p>
      <StatDeltaPill v-if="delta" :delta="delta" />
    </div>
    <div class="flex items-baseline justify-between gap-2 mb-2">
      <span class="text-3xl font-semibold text-black tabular-nums leading-tight">{{ value }}</span>
      <span v-if="subtitle" class="text-[11px] text-black/35 truncate">{{ subtitle }}</span>
    </div>
    <div class="h-[52px] w-full">
      <VisXYContainer :data="chartSeries" :height="52" :y-domain="[0, yMax]">
        <VisArea :x="x" :y="y" :color="areaColor" />
        <VisLine :x="x" :y="y" :color="color" :line-width="2" />
        <VisTooltip :horizontal-shift="12" />
        <VisCrosshair :template="tooltipTemplate" :color="color" />
      </VisXYContainer>
    </div>
  </div>
</template>
