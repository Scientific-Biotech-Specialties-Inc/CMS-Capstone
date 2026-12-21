<script setup lang="ts">
import { computed, ref, watch, onMounted } from 'vue'
import { useRouter } from 'vue-router'
import { Plus } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { useToast } from '@/composables/useToast'
import { useAuth } from '@/composables/useAuth'
import { useUrlNumberParam, useUrlStringParam } from '@/composables/useUrlQueryState'
import SalesRequestsTable      from './SalesRequestsTable.vue'
import StatDeltaPill           from '@/components/shared/StatDeltaPill.vue'
import { requestContractRouteId } from '@/types/contractRequest'
import type { ContractRequest, RequestFilterTab } from '@/types/contractRequest'
import { computeRequestStatDeltas } from '@/utils/statDelta'

const { success, error } = useToast()
const { state: authState, hasPermission } = useAuth()
const router = useRouter()

import { useApiCache } from '@/composables/useApiCache'
import { onDomainSync } from '@/composables/useRealtimeSync'
import { sortByCreatedAt, type SortDirection } from '@/utils/contractSort'

const { state: cacheState, fetchRequests: fetchRequestsCached } = useApiCache()

const requests = computed(() => cacheState.requests || [])
const loading  = computed(() => cacheState.requestsLoading)

async function fetchRequests() {
  try {
    const userId = authState.user?.id
    await fetchRequestsCached(userId)
  } catch {
    error('Network error', 'Could not reach the server.')
  }
}

onMounted(fetchRequests)

onDomainSync(['contracts', 'approvals'], () => {
  void fetchRequestsCached(authState.user?.id, true, true).catch(() => {})
})

const followedUpIds = ref<string[]>([])

const activeFilter = useUrlStringParam<RequestFilterTab>('tab', 'all')
const sortDir      = useUrlStringParam<SortDirection>('sort', 'desc', ['asc', 'desc'])
const searchQuery  = useUrlStringParam('q', '')
const currentPage  = useUrlNumberParam('page', 1)
const itemsPerPage = 15

const statCards = computed(() => ({
  total:     requests.value.length,
  pending:   requests.value.filter(r => r.status === 'Pending').length,
  reviewing: requests.value.filter(r => r.status === 'Under Review').length,
  rejected:  requests.value.filter(r => r.status === 'Rejected').length,
}))

const requestDeltas = computed(() => computeRequestStatDeltas(requests.value))

const statCardList = computed(() => [
  { label: 'Total Requests', value: statCards.value.total,     valueClass: 'text-black',   delta: requestDeltas.value.total },
  { label: 'Pending',        value: statCards.value.pending,   valueClass: 'text-black',   delta: requestDeltas.value.pending },
  { label: 'Under Review',   value: statCards.value.reviewing, valueClass: 'text-black',   delta: requestDeltas.value.reviewing },
  { label: 'Rejected',       value: statCards.value.rejected,  valueClass: 'text-red-600', delta: requestDeltas.value.rejected },
])

const filtered = computed(() => {
  const q = searchQuery.value.toLowerCase()
  const list = requests.value.filter(r => {
    const bySearch = !q
      || r.id.toLowerCase().includes(q)
      || r.businessPartner.toLowerCase().includes(q)
      || r.category.toLowerCase().includes(q)
    const byFilter =
      activeFilter.value === 'all'       ? true :
      activeFilter.value === 'pending'   ? r.status === 'Pending' :
      activeFilter.value === 'reviewing' ? r.status === 'Under Review' :
      activeFilter.value === 'approved'  ? r.status === 'Approved' :
      r.status === 'Rejected'
    return bySearch && byFilter
  })
  return sortByCreatedAt(list, sortDir.value, r => r.requestDate, r => r.contractDbId)
})

watch([activeFilter, sortDir, searchQuery], () => { currentPage.value = 1 })

const paginated = computed(() =>
  filtered.value.slice((currentPage.value - 1) * itemsPerPage, currentPage.value * itemsPerPage)
)

function openDetail(r: ContractRequest) {
  router.push(`/sales/contracts/${requestContractRouteId(r)}`)
}

function handleFollowUp(id: string) {
  if (followedUpIds.value.includes(id)) return
  followedUpIds.value = [...followedUpIds.value, id]
  const r = requests.value.find(x => x.id === id)
  success('Follow-up sent', `The manager has been notified about ${r?.businessPartner ?? id}.`)
}
</script>

<template>
  <div class="p-8 space-y-6">

    <!-- Header -->
    <div class="flex items-start justify-between">
      <div>
        <h1 class="text-xl font-semibold text-black">My Contract Requests</h1>
        <p class="text-sm text-black/40 mt-0.5">Track and manage your contract submissions.</p>
      </div>
      <Button v-if="hasPermission('cms.contracts.create')" @click="router.push('/sales/contracts/create')" class="h-9 w-9 p-0 bg-brand-navy hover:bg-brand-dark text-white rounded-lg shadow-sm">
        <Plus class="w-5 h-5" />
      </Button>
    </div>

    <!-- Stat cards -->
    <div class="grid grid-cols-2 xl:grid-cols-4 gap-4">
      <template v-if="loading">
        <div v-for="i in 4" :key="i"
          class="bg-white rounded-lg border border-black/8 px-6 py-5 shadow-sm">
          <div class="h-3.5 w-24 bg-black/5 animate-pulse rounded mb-4"></div>
          <div class="flex items-end justify-between gap-2">
            <div class="h-8 w-12 bg-black/5 animate-pulse rounded"></div>
            <div class="h-5 w-10 bg-black/5 animate-pulse rounded mb-0.5"></div>
          </div>
        </div>
      </template>
      <template v-else>
        <div v-for="card in statCardList" :key="card.label"
          class="bg-white rounded-lg border border-black/8 px-6 py-5 shadow-sm">
          <p class="text-xs font-medium text-black/40 uppercase tracking-wide mb-3">{{ card.label }}</p>
          <div class="flex items-end justify-between gap-2">
            <span class="text-3xl font-semibold tabular-nums" :class="card.valueClass">{{ card.value }}</span>
            <StatDeltaPill :delta="card.delta" />
          </div>
        </div>
      </template>
    </div>

    <!-- Table -->
    <SalesRequestsTable
      :loading="loading"
      :paginated="paginated"
      :filtered="filtered"
      :active-filter="activeFilter"
      :sort-dir="sortDir"
      :search-query="searchQuery"
      :current-page="currentPage"
      :items-per-page="itemsPerPage"
      :followed-up-ids="followedUpIds"
      @open-detail="openDetail"
      @follow-up="handleFollowUp"
      @update:active-filter="activeFilter = $event"
      @update:sort-dir="sortDir = $event"
      @update:search-query="searchQuery = $event"
      @update:current-page="currentPage = $event"
    />

  </div>
</template>
