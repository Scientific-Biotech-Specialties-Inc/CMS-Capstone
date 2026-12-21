<script setup lang="ts">
import { computed, onMounted, watch } from 'vue'
import { AlertTriangle, Coins, Flame, Receipt, Search, TrendingUp } from 'lucide-vue-next'
import { useAnalytics } from '@/composables/useAnalytics'
import { onDomainSync } from '@/composables/useRealtimeSync'
import { useUrlNumberParam, useUrlStringParam } from '@/composables/useUrlQueryState'
import SortOrderToggle from '@/components/shared/SortOrderToggle.vue'
import TablePagination from '@/components/shared/TablePagination.vue'
import {
  EXECUTION_STATUS_HIERARCHY,
  MARGIN_STATUS_HIERARCHY,
  sortContractMargins,
  type SortDirection,
} from '@/utils/contractSort'
import type { ContractMarginItem } from '@/types/analytics'

const ITEMS_PER_PAGE = 10

const { contractMargins, loadingContractMargins, error, fetchContractMargins } = useAnalytics()
const searchQuery = useUrlStringParam('cm_q', '')
const approvalStatusFilter = useUrlStringParam('cm_approval', '', ['', 'Approved', 'Pending'] as const)
const valueFilter = useUrlStringParam('cm_value', '', ['', 'with_value', 'no_value'] as const)
const marginStatusFilter = useUrlStringParam('cm_margin', '')
const executionStatusFilter = useUrlStringParam('cm_stage', '')
const sortDir = useUrlStringParam<SortDirection>('cm_sort', 'desc', ['desc', 'asc'] as const)
const currentPage = useUrlNumberParam('cm_page', 1, 1)

onMounted(() => {
  fetchContractMargins()
})

onDomainSync(['contracts', 'execution', 'approvals'], () => {
  void fetchContractMargins()
})

watch([searchQuery, approvalStatusFilter, valueFilter, marginStatusFilter, executionStatusFilter, sortDir], () => {
  if (currentPage.value !== 1) currentPage.value = 1
})

function formatCurrency(val: number | null): string {
  if (val === null) return '—'
  return new Intl.NumberFormat('en-PH', { style: 'currency', currency: 'PHP', maximumFractionDigits: 2 }).format(val)
}

function getApprovalBadge(status: string | null | undefined): { label: string; classes: string } {
  const normalized = (status ?? 'Approved').trim()
  if (normalized.toLowerCase() === 'pending') {
    return { label: 'Pending', classes: 'bg-amber-50 text-amber-700 border-amber-200' }
  }
  return { label: 'Approved', classes: 'bg-emerald-50 text-emerald-700 border-emerald-200' }
}

function getMarginBadge(item: ContractMarginItem): { label: string; classes: string } {
  if (item.burnRatePct === null) {
    return { label: 'No Value Set', classes: 'bg-black/5 text-black/55 border-black/10' }
  }
  if (item.burnRatePct >= 100) {
    return { label: 'Over Budget', classes: 'bg-red-50 text-red-700 border-red-200' }
  }
  if (item.burnRatePct >= 75) {
    return { label: 'Watch', classes: 'bg-amber-50 text-amber-700 border-amber-200' }
  }
  return { label: 'Healthy', classes: 'bg-emerald-50 text-emerald-700 border-emerald-200' }
}

const filteredContracts = computed<ContractMarginItem[]>(() => {
  const list = contractMargins.value?.contracts ?? []
  const q = searchQuery.value.trim().toLowerCase()
  const af = approvalStatusFilter.value
  const vf = valueFilter.value
  const ms = marginStatusFilter.value
  const es = executionStatusFilter.value

  const matches = list.filter(c => {
    const hasValue = c.totalContractValue !== null && c.totalContractValue > 0
    const approval = (c.approvalStatus ?? 'Approved').trim()
    const byQuery = !q
      || (c.contractCode ?? '').toLowerCase().includes(q)
      || (c.clientName ?? '').toLowerCase().includes(q)
      || (c.category ?? '').toLowerCase().includes(q)
    const byApproval = !af || approval.toLowerCase() === af.toLowerCase()
    const byValue = !vf || (vf === 'with_value' ? hasValue : !hasValue)
    const byMargin = !ms || getMarginBadge(c).label === ms
    const byExecution = !es || c.workflowStatus === es
    return byQuery && byApproval && byValue && byMargin && byExecution
  })

  return sortContractMargins(matches, sortDir.value)
})

const totalPages = computed(() => Math.max(1, Math.ceil(filteredContracts.value.length / ITEMS_PER_PAGE)))
const effectivePage = computed(() => Math.min(Math.max(1, currentPage.value), totalPages.value))

watch(totalPages, (maxPage) => {
  if (currentPage.value > maxPage) currentPage.value = maxPage
})

const paginatedContracts = computed<ContractMarginItem[]>(() => {
  const start = (effectivePage.value - 1) * ITEMS_PER_PAGE
  return filteredContracts.value.slice(start, start + ITEMS_PER_PAGE)
})

const rangeLabel = computed(() => {
  const total = filteredContracts.value.length
  if (total === 0) return 'Showing 0 contracts'
  const start = (effectivePage.value - 1) * ITEMS_PER_PAGE + 1
  const end = Math.min(effectivePage.value * ITEMS_PER_PAGE, total)
  return `Showing ${start}–${end} of ${total} contract${total === 1 ? '' : 's'}`
})
</script>

<template>
  <div class="space-y-6">
    <!-- Skeleton loader during fetch -->
    <div v-if="loadingContractMargins" class="space-y-6 animate-pulse">
      <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
        <div v-for="i in 4" :key="i" class="bg-white rounded-lg border border-black/8 p-6 shadow-xs">
          <div class="h-3 w-28 bg-black/5 rounded mb-4"></div>
          <div class="h-7 w-24 bg-black/5 rounded"></div>
        </div>
      </div>
      <div class="bg-white rounded-lg border border-black/8 p-6 h-64"></div>
    </div>

    <div v-else-if="error" class="bg-red-50 border border-red-200 rounded-lg p-6 text-sm text-red-700">
      {{ error }}
    </div>

    <template v-else-if="contractMargins">
      <div
        v-if="!contractMargins.sermsConnected"
        class="flex items-center gap-3 bg-amber-50 border border-amber-200 rounded-lg px-4 py-3 text-xs text-amber-800"
      >
        <AlertTriangle class="w-4 h-4 shrink-0 text-amber-600" />
        <span>SERMS expense service is currently unreachable. Showing active contract values with ₱0.00 recorded expenses.</span>
      </div>

      <!-- Summary KPI Cards -->
      <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
        <div class="bg-white rounded-lg border border-black/8 p-6 shadow-xs">
          <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-semibold text-black/50 uppercase tracking-wider">Active Contracts</span>
            <Receipt class="w-4 h-4 text-brand-navy" />
          </div>
          <p class="text-2xl font-bold text-black tabular-nums">{{ contractMargins.summary.contractsCount }}</p>
        </div>

        <div class="bg-white rounded-lg border border-black/8 p-6 shadow-xs">
          <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-semibold text-black/50 uppercase tracking-wider">Total Contract Value</span>
            <Coins class="w-4 h-4 text-brand-blue" />
          </div>
          <p class="text-2xl font-bold text-black tabular-nums">{{ formatCurrency(contractMargins.summary.totalContractValue) }}</p>
        </div>

        <div class="bg-white rounded-lg border border-black/8 p-6 shadow-xs">
          <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-semibold text-black/50 uppercase tracking-wider">Actual SERMS Expenses</span>
            <Flame class="w-4 h-4 text-amber-600" />
          </div>
          <p class="text-2xl font-bold text-black tabular-nums">{{ formatCurrency(contractMargins.summary.totalExpenses) }}</p>
        </div>

        <div class="bg-white rounded-lg border border-black/8 p-6 shadow-xs">
          <div class="flex items-center justify-between mb-2">
            <span class="text-xs font-semibold text-black/50 uppercase tracking-wider">True Net Margin</span>
            <TrendingUp class="w-4 h-4 text-emerald-600" />
          </div>
          <p class="text-2xl font-bold text-emerald-700 tabular-nums">{{ formatCurrency(contractMargins.summary.totalNetMargin) }}</p>
        </div>
      </div>

      <!-- Table Card -->
      <div class="bg-white rounded-lg border border-black/8 shadow-xs overflow-hidden">
        <div class="p-6 border-b border-black/8 flex flex-col xl:flex-row xl:items-center xl:justify-between gap-4">
          <div>
            <h2 class="text-base font-semibold text-black">Contract Burn Rate &amp; True Net Margin</h2>
            <p class="text-xs text-black/50 mt-0.5">Approved contracts appear first, followed by Pending contracts. Top KPI totals count Approved contracts only.</p>
          </div>
          <div class="flex flex-wrap items-center gap-2">
            <select
              v-model="approvalStatusFilter"
              aria-label="Filter by approval status"
              class="h-8 rounded-lg border border-black/12 bg-white px-2.5 text-xs text-black/75 focus:border-brand-blue focus:outline-none"
            >
              <option value="">All Approval Statuses</option>
              <option value="Approved">Approved</option>
              <option value="Pending">Pending</option>
            </select>
            <select
              v-model="valueFilter"
              aria-label="Filter by contract value"
              class="h-8 rounded-lg border border-black/12 bg-white px-2.5 text-xs text-black/75 focus:border-brand-blue focus:outline-none"
            >
              <option value="">All Values</option>
              <option value="with_value">With Value</option>
              <option value="no_value">No Value Set</option>
            </select>
            <select
              v-model="marginStatusFilter"
              aria-label="Filter by margin status"
              class="h-8 rounded-lg border border-black/12 bg-white px-2.5 text-xs text-black/75 focus:border-brand-blue focus:outline-none"
            >
              <option value="">All Margin Statuses</option>
              <option v-for="s in MARGIN_STATUS_HIERARCHY" :key="s" :value="s">{{ s }}</option>
            </select>
            <select
              v-model="executionStatusFilter"
              aria-label="Filter by execution status"
              class="h-8 rounded-lg border border-black/12 bg-white px-2.5 text-xs text-black/75 focus:border-brand-blue focus:outline-none"
            >
              <option value="">All Execution Stages</option>
              <option v-for="stage in EXECUTION_STATUS_HIERARCHY" :key="stage" :value="stage">{{ stage }}</option>
            </select>
            <SortOrderToggle v-model="sortDir" />
            <div class="relative w-full sm:w-56">
              <Search class="w-4 h-4 text-black/40 absolute left-3 top-1/2 -translate-y-1/2" />
              <input
                v-model="searchQuery"
                type="text"
                placeholder="Search contract or client..."
                class="w-full h-8 pl-9 pr-3 text-xs rounded-lg border border-black/15 focus:outline-none focus:border-brand-blue"
              />
            </div>
          </div>
        </div>

        <div class="overflow-x-auto">
          <table class="w-full text-left border-collapse">
            <thead>
              <tr class="bg-black/2 border-b border-black/8 text-xs font-semibold text-black/60">
                <th class="py-3 px-6">Contract</th>
                <th class="py-3 px-4">Client</th>
                <th class="py-3 px-4 text-right">Contract Value</th>
                <th class="py-3 px-4 text-right">Actual Expenses</th>
                <th class="py-3 px-4 text-right">Burn Rate</th>
                <th class="py-3 px-4 text-right">True Net Margin</th>
                <th class="py-3 px-6 text-right">Status</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-black/6 text-sm">
              <tr v-if="paginatedContracts.length === 0">
                <td colspan="7" class="py-8 text-center text-xs text-black/45">
                  No contracts found matching your filter.
                </td>
              </tr>
              <tr v-for="row in paginatedContracts" :key="row.contractId" class="hover:bg-black/2 transition-colors">
                <td class="py-3.5 px-6">
                  <div class="flex items-center gap-2">
                    <p class="font-semibold text-black text-xs">{{ row.contractCode || `#${row.contractId}` }}</p>
                    <span
                      class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-medium border"
                      :class="getApprovalBadge(row.approvalStatus).classes"
                    >
                      {{ getApprovalBadge(row.approvalStatus).label }}
                    </span>
                  </div>
                  <p class="text-xs text-black/45 mt-0.5">
                    {{ row.category || 'Uncategorized' }}
                    <span v-if="row.workflowStatus" class="text-black/35"> · {{ row.workflowStatus }}</span>
                  </p>
                </td>
                <td class="py-3.5 px-4 text-xs font-medium text-black/80">{{ row.clientName || '—' }}</td>
                <td class="py-3.5 px-4 text-right text-xs font-medium text-black tabular-nums">
                  {{ formatCurrency(row.totalContractValue) }}
                </td>
                <td class="py-3.5 px-4 text-right">
                  <p class="text-xs font-semibold text-black tabular-nums">{{ formatCurrency(row.actualExpenses) }}</p>
                  <p class="text-[11px] text-black/45 tabular-nums">
                    Travel {{ formatCurrency(row.expenseBreakdown.travel) }} · Parts {{ formatCurrency(row.expenseBreakdown.spareParts) }}
                  </p>
                </td>
                <td class="py-3.5 px-4 text-right text-xs font-semibold tabular-nums text-black">
                  {{ row.burnRatePct !== null ? `${row.burnRatePct}%` : '—' }}
                </td>
                <td class="py-3.5 px-4 text-right text-xs font-bold tabular-nums" :class="(row.trueNetMargin ?? 0) < 0 ? 'text-red-600' : 'text-emerald-700'">
                  {{ formatCurrency(row.trueNetMargin) }}
                </td>
                <td class="py-3.5 px-6 text-right">
                  <span
                    class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-medium border"
                    :class="getMarginBadge(row).classes"
                  >
                    {{ getMarginBadge(row).label }}
                  </span>
                </td>
              </tr>
            </tbody>
          </table>
        </div>

        <div class="px-6 py-4 border-t border-black/8 flex flex-col sm:flex-row sm:items-center sm:justify-between gap-2">
          <p class="text-xs text-black/50">{{ rangeLabel }}</p>
          <TablePagination
            v-if="filteredContracts.length > ITEMS_PER_PAGE"
            :current-page="effectivePage"
            :total-items="filteredContracts.length"
            :items-per-page="ITEMS_PER_PAGE"
            :current-page-items-count="paginatedContracts.length"
            @update:current-page="currentPage = $event"
          />
        </div>
      </div>
    </template>
  </div>
</template>
