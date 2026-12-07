<script setup lang="ts">
import { BRAND_HEX } from '@/constants/theme'
import { computed } from 'vue'
import { contractLifecycle } from '@/types/contract'
import type { Contract } from '@/types/contract'
import type { TimeFilterOption } from '@/composables/useTimeFilter'
import { computeContractStatDeltas, computeUserStatDeltas } from '@/utils/statDelta'
import { buildContractSparklines } from '@/utils/dashboardSeries'
import KpiSparklineCard from '@/components/shared/KpiSparklineCard.vue'

const props = defineProps<{
  contracts: (Contract & { days: number })[]
  allContracts?: (Contract & { days: number })[]
  users?: { role?: string; createdAt?: string | null }[]
  employeesCount: number
  timeFilter?: TimeFilterOption
  selectedYear?: number | null
}>()

const statCards = computed(() => {
  const total = props.contracts.length
  const expiring = props.contracts.filter(c => contractLifecycle(c) === 'expiring').length
  const expired = props.contracts.filter(c => contractLifecycle(c) === 'expired').length
  const totalEmployees = props.employeesCount

  const contractDeltas = computeContractStatDeltas(props.allContracts ?? props.contracts, {
    filter: props.timeFilter ?? 'all',
    selectedYear: props.selectedYear ?? null,
  })
  const userDeltas = computeUserStatDeltas(props.users ?? [], [], {
    filter: props.timeFilter ?? 'all',
    selectedYear: props.selectedYear ?? null,
  })

  const series = buildContractSparklines(props.contracts, props.users ?? [], {
    timeFilter: props.timeFilter ?? 'all',
    selectedYear: props.selectedYear ?? null,
  })

  return [
    { label: 'Total Contracts', value: total, delta: contractDeltas.total, series: series.totalSeries, color: BRAND_HEX.navy, unit: 'contracts' },
    { label: 'Expiring Soon', value: expiring, delta: contractDeltas.expiring, series: series.expiringSeries, color: '#F59E0B', unit: 'contracts' },
    { label: 'Expired', value: expired, delta: contractDeltas.expired, series: series.expiredSeries, color: '#EF4444', unit: 'contracts' },
    { label: 'Total Employees', value: totalEmployees, delta: userDeltas.total, series: series.employeeSeries, color: BRAND_HEX.blue, unit: 'users' },
  ]
})
</script>

<template>
  <div class="grid grid-cols-2 xl:grid-cols-4 gap-4">
    <KpiSparklineCard
      v-for="card in statCards"
      :key="card.label"
      :label="card.label"
      :value="card.value"
      :delta="card.delta"
      :series="card.series"
      :color="card.color"
      :unit-label="card.unit"
    />
  </div>
</template>
