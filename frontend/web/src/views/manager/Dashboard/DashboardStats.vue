<script setup lang="ts">
import { BRAND_HEX } from '@/constants/theme'
import { computed } from 'vue'
import { contractLifecycle } from '@/types/contract'
import type { Contract } from '@/types/contract'
import { TIME_FILTER_LABELS, type TimeFilterOption } from '@/composables/useTimeFilter'
import { computeContractStatDeltas } from '@/utils/statDelta'
import { buildContractSparklines } from '@/utils/dashboardSeries'
import KpiSparklineCard from '@/components/shared/KpiSparklineCard.vue'

const props = defineProps<{
  contracts: (Contract & { days: number })[]
  allContracts?: (Contract & { days: number })[]
  timeFilter?: TimeFilterOption
  selectedYear?: number | null
}>()

const periodCaption = computed(() => {
  if (props.selectedYear !== null && props.selectedYear !== undefined) {
    return `Year ${props.selectedYear}`
  }
  return TIME_FILTER_LABELS[props.timeFilter ?? 'all']
})

const stats = computed(() => {
  const approvedContracts = props.contracts.filter(c => c.approvalStatus === 'Approved')
  const total = approvedContracts.length
  const active = approvedContracts.filter(c => contractLifecycle(c) === 'active').length
  const expiring = approvedContracts.filter(c => contractLifecycle(c) === 'expiring').length
  const expired = approvedContracts.filter(c => contractLifecycle(c) === 'expired').length

  const deltas = computeContractStatDeltas(props.allContracts ?? props.contracts, {
    filter: props.timeFilter ?? 'all',
    selectedYear: props.selectedYear ?? null,
    approvedOnly: true,
  })

  const series = buildContractSparklines(props.contracts, [], {
    timeFilter: props.timeFilter ?? 'all',
    selectedYear: props.selectedYear ?? null,
  })

  return [
    { label: 'Total Contracts', value: total, delta: deltas.total, sub: periodCaption.value, series: series.totalSeries, color: BRAND_HEX.navy },
    { label: 'Active',          value: active, delta: deltas.active, sub: 'Currently running', series: series.activeSeries, color: '#10B981' },
    { label: 'Expiring Soon',   value: expiring, delta: deltas.expiring, sub: 'Within 30 days', series: series.expiringSeries, color: '#F59E0B' },
    { label: 'Expired',         value: expired, delta: deltas.expired, sub: 'Past end date', series: series.expiredSeries, color: '#EF4444' },
  ]
})
</script>

<template>
  <div class="grid grid-cols-2 xl:grid-cols-4 gap-4">
    <KpiSparklineCard
      v-for="s in stats"
      :key="s.label"
      :label="s.label"
      :value="s.value"
      :subtitle="s.sub"
      :delta="s.delta"
      :series="s.series"
      :color="s.color"
      unit-label="contracts"
    />
  </div>
</template>
