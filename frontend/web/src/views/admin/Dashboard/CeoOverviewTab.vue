<script setup lang="ts">
import { computed, ref } from 'vue'
import type { Contract } from '@/types/contract'
import TimeFilterBar from '@/components/shared/TimeFilterBar.vue'
import YearFilterSelect from '@/components/shared/YearFilterSelect.vue'
import { useTimeFilter, isWithinRange, dateRangeFor, yearRange, parseLocalDate } from '@/composables/useTimeFilter'
import DashboardStats from './DashboardStats.vue'
import ContractTrendChart from './ContractTrendChart.vue'
import ContractStatusChart from './ContractStatusChart.vue'
import RenewalPipelineChart from './RenewalPipelineChart.vue'
import WorkflowBottleneckChart from './WorkflowBottleneckChart.vue'
import UserPartnerAnalyticsChart from './UserPartnerAnalyticsChart.vue'
import ContractsByRegionChart from './ContractsByRegionChart.vue'
import BusinessPartnersOverviewChart from './BusinessPartnersOverviewChart.vue'

interface DashUser {
  id: string
  name: string
  email: string
  role: 'Admin' | 'Manager' | 'Sales'
  status: 'Active' | 'Inactive'
  createdAt?: string | null
}

interface PartnerItem {
  id: string
  name: string
  region: string
  status: string
  type: 'Partner' | 'Supplier'
  createdAt: string | null
}

const props = defineProps<{
  contracts: (Contract & { days: number })[]
  users: DashUser[]
  partners: PartnerItem[]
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
    return props.contracts.filter(c => isWithinRange(c.startDate, yearRange(selectedYear.value!)))
  }
  if (filter.value === 'all') return props.contracts
  return props.contracts.filter(c => isWithinRange(c.startDate, dateRangeFor(filter.value)))
})
</script>

<template>
  <div class="space-y-6">
    <div class="flex items-center justify-between flex-wrap gap-3">
      <p class="text-sm text-black/45">Executive portfolio health, workflow throughput, and regional exposure.</p>
      <div class="flex items-center gap-2.5 flex-wrap max-w-full">
        <TimeFilterBar :model-value="selectedYear !== null ? null : filter" @update:model-value="handleFilterChange" />
        <YearFilterSelect :model-value="selectedYear" :available-years="availableYears" @update:model-value="handleYearChange" />
      </div>
    </div>

    <DashboardStats
      :contracts="scopedContracts"
      :all-contracts="contracts"
      :users="users"
      :employees-count="users.length"
      :time-filter="filter"
      :selected-year="selectedYear"
    />

    <div class="grid grid-cols-1 xl:grid-cols-5 gap-6">
      <div class="xl:col-span-3">
        <ContractTrendChart :contracts="contracts" :time-filter="filter" :year="selectedYear" />
      </div>
      <div class="xl:col-span-2">
        <ContractStatusChart :contracts="scopedContracts" />
      </div>
    </div>

    <div class="grid grid-cols-1 xl:grid-cols-5 gap-6">
      <div class="xl:col-span-3">
        <RenewalPipelineChart :contracts="scopedContracts" />
      </div>
      <div class="xl:col-span-2">
        <WorkflowBottleneckChart :contracts="scopedContracts" />
      </div>
    </div>

    <UserPartnerAnalyticsChart :users="users" :partners="partners" />
    <ContractsByRegionChart :contracts="scopedContracts" />
    <BusinessPartnersOverviewChart :partners="partners" :time-filter="filter" />
  </div>
</template>
