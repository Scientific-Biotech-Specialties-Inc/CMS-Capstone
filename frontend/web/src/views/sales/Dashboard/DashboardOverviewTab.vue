<script setup lang="ts">
import { BRAND_HEX } from '@/constants/theme'
import { computed, ref } from 'vue'
import { contractLifecycle } from '@/types/contract'
import type { Contract } from '@/types/contract'
import type { ContractRequest } from '@/types/contractRequest'
import TimeFilterBar from '@/components/shared/TimeFilterBar.vue'
import YearFilterSelect from '@/components/shared/YearFilterSelect.vue'
import KpiSparklineCard from '@/components/shared/KpiSparklineCard.vue'
import { useTimeFilter, isWithinRange, dateRangeFor, yearRange, parseLocalDate } from '@/composables/useTimeFilter'
import { computeContractStatDeltas, computeRequestStatDeltas } from '@/utils/statDelta'
import { buildContractSparklines, buildRequestSparklines } from '@/utils/dashboardSeries'
import RecentRequestsTable from './RecentRequestsTable.vue'
import ContractStatusPanel from './ContractStatusPanel.vue'
import SalesTrendChart from './SalesTrendChart.vue'
import SalesStatusChart from './SalesStatusChart.vue'
import SalesCategoryChart from './SalesCategoryChart.vue'

const props = defineProps<{
  contracts: (Contract & { days: number })[]
  requests: ContractRequest[]
}>()

const { filter, setFilter } = useTimeFilter('all')
const selectedYear = ref<number | null>(null)

function handleFilterChange(option: typeof filter.value) {
  selectedYear.value = null
  setFilter(option)
}

function handleYearChange(year: number | null) {
  selectedYear.value = year
}

const availableYears = computed(() => {
  const years = new Set<number>()
  props.contracts.forEach(c => {
    const d = parseLocalDate(c.startDate)
    if (d) years.add(d.getFullYear())
  })
  return Array.from(years).sort((a, b) => b - a)
})

const scopedContracts = computed(() => {
  if (selectedYear.value !== null) {
    const range = yearRange(selectedYear.value)
    return props.contracts.filter(c => isWithinRange(c.startDate, range))
  }
  if (filter.value === 'all') {
    return props.contracts
  }
  const range = dateRangeFor(filter.value)
  return props.contracts.filter(c => isWithinRange(c.startDate, range))
})

const scopedRequests = computed(() => {
  if (selectedYear.value !== null) {
    const range = yearRange(selectedYear.value)
    return props.requests.filter(r => isWithinRange(r.requestDate, range))
  }
  if (filter.value === 'all') {
    return props.requests
  }
  const range = dateRangeFor(filter.value)
  return props.requests.filter(r => isWithinRange(r.requestDate, range))
})

const recentRequests = computed(() => props.requests.slice(0, 6))

const statCards = computed(() => {
  const approvedContractDeltas = computeContractStatDeltas(props.contracts, {
    filter: filter.value,
    selectedYear: selectedYear.value,
    approvedOnly: true,
  })
  const allContractDeltas = computeContractStatDeltas(props.contracts, {
    filter: filter.value,
    selectedYear: selectedYear.value,
  })
  const requestDeltas = computeRequestStatDeltas(props.requests, {
    filter: filter.value,
    selectedYear: selectedYear.value,
  })

  const contractSeries = buildContractSparklines(scopedContracts.value, [], {
    timeFilter: filter.value,
    selectedYear: selectedYear.value,
  })
  const requestSeries = buildRequestSparklines(scopedRequests.value, {
    timeFilter: filter.value,
    selectedYear: selectedYear.value,
  })

  return [
    { label: 'My Contracts',  value: scopedContracts.value.filter(c => c.approvalStatus === 'Approved').length, delta: approvedContractDeltas.total, series: contractSeries.totalSeries, color: BRAND_HEX.navy, unit: 'contracts' },
    { label: 'Pending',       value: scopedRequests.value.filter(r => r.status === 'Pending' || r.status === 'Under Review').length, delta: requestDeltas.pendingOrReviewing, series: requestSeries.pendingSeries, color: '#F59E0B', unit: 'requests' },
    { label: 'Expiring Soon', value: scopedContracts.value.filter(c => contractLifecycle(c) === 'expiring').length, delta: allContractDeltas.expiring, series: contractSeries.expiringSeries, color: '#EF4444', unit: 'contracts' },
    { label: 'Approved',      value: scopedRequests.value.filter(r => r.status === 'Approved').length, delta: requestDeltas.approved, series: requestSeries.approvedSeries, color: '#10B981', unit: 'requests' },
  ]
})
</script>

<template>
  <div class="space-y-6">

    <div class="flex items-center justify-between flex-wrap gap-3">
      <p class="text-sm text-black/40">An overview of your own contracts and requests.</p>
      <div class="flex items-center gap-2.5 flex-wrap max-w-full">
        <TimeFilterBar :model-value="selectedYear !== null ? null : filter" @update:model-value="handleFilterChange" />
        <YearFilterSelect :model-value="selectedYear" :available-years="availableYears" @update:model-value="handleYearChange" />
      </div>
    </div>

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

    <div class="grid grid-cols-1 xl:grid-cols-5 gap-6">
      <div class="xl:col-span-3">
        <SalesTrendChart :contracts="contracts" :time-filter="filter" :year="selectedYear" />
      </div>
      <div class="xl:col-span-2">
        <SalesStatusChart :requests="scopedRequests" />
      </div>
    </div>

    <div class="grid grid-cols-1 xl:grid-cols-5 gap-6">
      <div class="xl:col-span-3">
        <SalesCategoryChart :contracts="scopedContracts" />
      </div>
      <div class="xl:col-span-2">
        <ContractStatusPanel :contracts="contracts" />
      </div>
    </div>

    <RecentRequestsTable :requests="recentRequests" />

  </div>
</template>
