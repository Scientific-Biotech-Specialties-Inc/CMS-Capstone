<script setup lang="ts">
import { BRAND_PALETTE } from '@/constants/theme'
import { Search, MoreHorizontal, Eye, Pencil, Filter, X, Trash2, CheckCircle, Flag } from 'lucide-vue-next'
import { ref, watch, computed, onMounted } from 'vue'
import { useContractTypes } from '@/composables/useContractTypes'
import { Popover, PopoverTrigger, PopoverContent } from '@/components/ui/popover'
import { useRouter } from 'vue-router'
import { useAuth } from '@/composables/useAuth'
import { Button } from '@/components/ui/button'
import {
  Table, TableBody, TableCell, TableHead, TableHeader, TableRow,
} from '@/components/ui/table'
import {
  DropdownMenu, DropdownMenuContent, DropdownMenuItem,
  DropdownMenuLabel, DropdownMenuSeparator, DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import {
  Select, SelectContent, SelectItem, SelectTrigger, SelectValue
} from '@/components/ui/select'
import TablePagination from '@/components/shared/TablePagination.vue'
import SortOrderToggle from '@/components/shared/SortOrderToggle.vue'
import { approvalStatusBadge, fmtDate, contractLifecycle, formatRemainingTime } from '@/types/contract'
import ContractLifecycleBadge from '@/components/shared/ContractLifecycleBadge.vue'
import ContractWorkflowStatusBadge from '@/components/shared/ContractWorkflowStatusBadge.vue'
import SourceSystemBadge from '@/components/shared/SourceSystemBadge.vue'
import type { ContractWithDays, StatusFilter, FilterTab } from '@/types/contract'
import { contractGroup, CONTRACT_GROUPS, groupCounts, APPROVAL_STATUS_HIERARCHY, EXECUTION_STATUS_HIERARCHY, type SortDirection } from '@/utils/contractSort'
import type { ContractGroupKey } from '@/utils/contractSort'
import { useRiskAssessment } from '@/composables/useRiskAssessment'
import type { RiskLevel } from '@/types/riskAssessment'
import { severityIconColor, severityLabel } from '@/types/riskAssessment'

const router = useRouter()
const { hasPermission } = useAuth()
const { fetchBulkLevels } = useRiskAssessment()

const aiRiskAssessmentVisible = computed(() => hasPermission('cms.ai.risk_assessment'))
const riskLevels = ref<Record<string, { riskLevel: RiskLevel, findingsCount: number, status: string }>>({})
const loadingRisk = ref(false)

const props = defineProps<{
  paginated:     ContractWithDays[]
  filtered:      ContractWithDays[]
  activeFilter:  FilterTab
  statusFilter:  StatusFilter
  statusOptions: { label: string; value: StatusFilter }[]
  executionStatusFilter?: string
  sortDir?:      SortDirection
  categoryFilter: string
  regionFilter:   string
  searchQuery:   string
  currentPage:   number
  itemsPerPage:  number
  startDateFilter?: string
  endDateFilter?:   string
  loading?:      boolean
  totalItems?:   number
}>()

watch(() => props.paginated, async (list) => {
  if (!aiRiskAssessmentVisible.value) return
  const ids = list.map(c => c.id)
  if (!ids.length) {
    riskLevels.value = {}
    return
  }
  loadingRisk.value = true
  const res = await fetchBulkLevels(ids)
  if (res) {
    riskLevels.value = res
  }
  loadingRisk.value = false
}, { immediate: true })

// ── Grouped sections (contract list ordering) ──────────────────────────
const groupMetaByKey = computed(() =>
  Object.fromEntries(CONTRACT_GROUPS.map(g => [g.key, g])) as Record<ContractGroupKey, typeof CONTRACT_GROUPS[number]>
)
const counts = computed(() => groupCounts(props.filtered))
const showGroupHeaders = false

function rowGroup(c: ContractWithDays): ContractGroupKey {
  return contractGroup(c)
}

// Headers repeat at the top of every page so context is never lost when paging.
function isGroupStart(index: number): boolean {
  if (index === 0) return true
  return contractGroup(props.paginated[index - 1]) !== contractGroup(props.paginated[index])
}

const emit = defineEmits<{
  openDetail:              [c: ContractWithDays]
  approve:                 [id: string]
  delete:                  [id: string]
  'update:activeFilter':          [v: FilterTab]
  'update:statusFilter':          [v: StatusFilter]
  'update:executionStatusFilter': [v: string]
  'update:sortDir':               [v: SortDirection]
  'update:categoryFilter':        [v: string]
  'update:regionFilter':          [v: string]
  'update:searchQuery':           [v: string]
  'update:currentPage':           [v: number]
  'update:startDateFilter':       [v: string]
  'update:endDateFilter':         [v: string]
}>()

const showFilterPopover = ref(false)

const draftCategory = ref(props.categoryFilter || '')
const draftRegion = ref(props.regionFilter || '')
const draftStatus = ref(props.statusFilter || '')
const draftExecutionStatus = ref(props.executionStatusFilter || '')
const draftStartDate = ref(props.startDateFilter || '')
const draftEndDate = ref(props.endDateFilter || '')

watch(showFilterPopover, (open) => {
  if (open) {
    draftCategory.value = props.categoryFilter || ''
    draftRegion.value = props.regionFilter || ''
    draftStatus.value = props.statusFilter || ''
    draftExecutionStatus.value = props.executionStatusFilter || ''
    draftStartDate.value = props.startDateFilter || ''
    draftEndDate.value = props.endDateFilter || ''
  }
})

function applyFilters() {
  emit('update:categoryFilter', draftCategory.value)
  emit('update:regionFilter', draftRegion.value)
  emit('update:statusFilter', draftStatus.value as StatusFilter)
  emit('update:executionStatusFilter', draftExecutionStatus.value)
  emit('update:startDateFilter', draftStartDate.value)
  emit('update:endDateFilter', draftEndDate.value)
  showFilterPopover.value = false
}

function clearAll() {
  draftCategory.value = ''
  draftRegion.value = ''
  draftStatus.value = ''
  draftExecutionStatus.value = ''
  draftStartDate.value = ''
  draftEndDate.value = ''

  emit('update:categoryFilter', '')
  emit('update:regionFilter', '')
  emit('update:statusFilter', '')
  emit('update:executionStatusFilter', '')
  emit('update:startDateFilter', '')
  emit('update:endDateFilter', '')
  showFilterPopover.value = false
}

const activeFilterChips = computed(() => {
  const chips = []
  if (props.categoryFilter) {
    chips.push({ key: 'category', label: `Category: ${props.categoryFilter}` })
  }
  if (props.regionFilter) {
    chips.push({ key: 'region', label: `Region: ${props.regionFilter}` })
  }
  if (props.statusFilter) {
    const label = props.statusOptions.find(o => o.value === props.statusFilter)?.label || props.statusFilter
    chips.push({ key: 'status', label: `Approval: ${label}` })
  }
  if (props.executionStatusFilter) {
    chips.push({ key: 'executionStatus', label: `Execution: ${props.executionStatusFilter}` })
  }
  if (props.startDateFilter) {
    chips.push({ key: 'startDate', label: `From: ${props.startDateFilter}` })
  }
  if (props.endDateFilter) {
    chips.push({ key: 'endDate', label: `To: ${props.endDateFilter}` })
  }
  return chips
})

function removeChip(key: string) {
  if (key === 'category') emit('update:categoryFilter', '')
  if (key === 'region') emit('update:regionFilter', '')
  if (key === 'status') emit('update:statusFilter', '')
  if (key === 'executionStatus') emit('update:executionStatusFilter', '')
  if (key === 'startDate') emit('update:startDateFilter', '')
  if (key === 'endDate') emit('update:endDateFilter', '')
}

const filterTabs: { label: string; value: FilterTab }[] = [
  { label: 'All',               value: 'all'               },
  { label: 'Draft',             value: 'draft'             },
  { label: 'Pending Execution', value: 'pending_execution' },
  { label: 'Active',            value: 'active'            },
  { label: 'Expiring Soon',     value: 'expiring'          },
  { label: 'Expired',           value: 'expired'           },
  { label: 'Inactive',          value: 'inactive'          },
]

const palette = BRAND_PALETTE
function initials(name: string) {
  return name.split(' ').map(n => n[0]).join('').toUpperCase().slice(0, 2)
}
function avatarColor(name: string) {
  let h = 0
  for (const c of name) h = (h * 31 + c.charCodeAt(0)) & 0xffff
  return palette[h % palette.length]
}

const { contractTypes, fetchContractTypes } = useContractTypes()
onMounted(() => { void fetchContractTypes() })
const categories = computed(() => contractTypes.value)

</script>

<template>
  <div class="bg-white rounded-lg border border-black/8 shadow-sm overflow-hidden">

    <div class="px-6 pt-5 pb-4 border-b border-black/5">
      <h2 class="text-sm font-semibold text-black">
        All Contracts <span class="text-black/30 font-normal">({{ totalItems !== undefined ? totalItems : filtered.length }})</span>
      </h2>
    </div>

    <!-- Filters + search -->
    <div class="flex flex-col 2xl:flex-row 2xl:items-center justify-between gap-3 px-4 sm:px-6 py-4 border-b border-black/5 bg-black/[0.005]">
      <div class="flex flex-wrap items-center gap-2.5 min-w-0">
        <!-- Tabs -->
        <div class="flex items-center gap-0.5 bg-black/4 rounded-md p-1 max-w-full overflow-x-auto">
          <button v-for="tab in filterTabs" :key="tab.value"
            @click="emit('update:activeFilter', tab.value)"
            class="flex items-center gap-1.5 px-3 py-1.5 text-xs sm:text-sm rounded transition-all font-medium whitespace-nowrap shrink-0"
            :class="activeFilter === tab.value
              ? 'bg-white text-black shadow-sm'
              : 'text-black/40 hover:text-black/60'">
            {{ tab.label }}
          </button>
        </div>

        <!-- Filters Popover Trigger -->
        <Popover v-model:open="showFilterPopover">
          <PopoverTrigger as-child>
            <Button variant="outline" class="h-9 gap-2 text-sm border-black/10 bg-white text-black/70 hover:text-black font-semibold shrink-0">
              <Filter class="w-4 h-4 text-black/40" />
              Filters
            </Button>
          </PopoverTrigger>
          <PopoverContent class="w-80 p-5 bg-white border border-black/10 shadow-lg rounded-lg space-y-4" align="start">
            <h3 class="text-sm font-semibold text-black">Filters</h3>
            
            <!-- Category -->
            <div class="space-y-1">
              <label class="text-[10px] font-semibold text-black/40 uppercase tracking-wider block">Category</label>
              <Select :model-value="draftCategory || '__all__'" @update:model-value="(v) => draftCategory = (v === '__all__' ? '' : v as string)">
                <SelectTrigger class="w-full h-8 rounded-md border-black/10 bg-white text-xs text-black/70 focus:ring-brand-blue/15">
                  <SelectValue placeholder="All Categories" />
                </SelectTrigger>
                <SelectContent class="bg-white border border-black/10 shadow-lg">
                  <SelectItem value="__all__">All Categories</SelectItem>
                  <SelectItem v-for="cat in categories" :key="cat" :value="cat">{{ cat }}</SelectItem>
                </SelectContent>
              </Select>
            </div>

            <!-- Region -->
            <div class="space-y-1">
              <label class="text-[10px] font-semibold text-black/40 uppercase tracking-wider block">Region</label>
              <Select :model-value="draftRegion || '__all__'" @update:model-value="(v) => draftRegion = (v === '__all__' ? '' : v as string)">
                <SelectTrigger class="w-full h-8 rounded-md border-black/10 bg-white text-xs text-black/70 focus:ring-brand-blue/15">
                  <SelectValue placeholder="All Regions" />
                </SelectTrigger>
                <SelectContent class="bg-white border border-black/10 shadow-lg">
                  <SelectItem value="__all__">All Regions</SelectItem>
                  <SelectItem value="Luzon">Luzon</SelectItem>
                  <SelectItem value="Visayas">Visayas</SelectItem>
                  <SelectItem value="Mindanao">Mindanao</SelectItem>
                </SelectContent>
              </Select>
            </div>

            <!-- Approval Status -->
            <div class="space-y-1">
              <label class="text-[10px] font-semibold text-black/40 uppercase tracking-wider block">Approval Status</label>
              <Select :model-value="draftStatus || '__all__'" @update:model-value="(v) => draftStatus = (v === '__all__' ? '' : (v as StatusFilter))">
                <SelectTrigger class="w-full h-8 rounded-md border-black/10 bg-white text-xs text-black/70 focus:ring-brand-blue/15">
                  <SelectValue placeholder="All Approval Statuses" />
                </SelectTrigger>
                <SelectContent class="bg-white border border-black/10 shadow-lg">
                  <SelectItem value="__all__">All Approval Statuses</SelectItem>
                  <SelectItem v-for="s in APPROVAL_STATUS_HIERARCHY" :key="s" :value="s">{{ s }}</SelectItem>
                </SelectContent>
              </Select>
            </div>

            <!-- Execution Status (Workflow Hierarchy) -->
            <div class="space-y-1">
              <label class="text-[10px] font-semibold text-black/40 uppercase tracking-wider block">Execution Status</label>
              <Select :model-value="draftExecutionStatus || '__all__'" @update:model-value="(v) => draftExecutionStatus = (v === '__all__' ? '' : (v as string))">
                <SelectTrigger class="w-full h-8 rounded-md border-black/10 bg-white text-xs text-black/70 focus:ring-brand-blue/15">
                  <SelectValue placeholder="All Execution Stages" />
                </SelectTrigger>
                <SelectContent class="bg-white border border-black/10 shadow-lg">
                  <SelectItem value="__all__">All Execution Stages</SelectItem>
                  <SelectItem v-for="stage in EXECUTION_STATUS_HIERARCHY" :key="stage" :value="stage">{{ stage }}</SelectItem>
                </SelectContent>
              </Select>
            </div>

            <!-- Date Range -->
            <div class="space-y-2 pt-1 border-t border-black/5">
              <label class="text-[10px] font-semibold text-black/40 uppercase tracking-wider block">Date Range</label>
              <div class="space-y-1.5">
                <div class="flex items-center justify-between gap-2">
                  <span class="text-[11px] font-medium text-black/65">Start Date</span>
                  <input type="date" v-model="draftStartDate"
                    class="h-7 w-36 rounded-md border border-black/10 bg-white px-2 text-xs focus:border-brand-blue focus:outline-none transition-colors" />
                </div>
                <div class="flex items-center justify-between gap-2">
                  <span class="text-[11px] font-medium text-black/65">End Date</span>
                  <input type="date" v-model="draftEndDate"
                    class="h-7 w-36 rounded-md border border-black/10 bg-white px-2 text-xs focus:border-brand-blue focus:outline-none transition-colors" />
                </div>
              </div>
            </div>

            <!-- Actions -->
            <div class="pt-3 border-t border-black/5 flex items-center justify-end gap-2">
              <Button variant="outline" size="sm" @click="clearAll"
                class="flex-1 h-8 text-xs border-black/15 text-black/65 hover:text-black hover:bg-black/4">
                Clear All
              </Button>
              <Button size="sm" @click="applyFilters"
                class="flex-1 h-8 text-xs bg-brand-navy hover:bg-brand-dark text-white font-medium shadow-sm">
                Apply Filters
              </Button>
            </div>
          </PopoverContent>
        </Popover>
      </div>

      <!-- Sort order + Search query input -->
      <div class="flex flex-wrap sm:flex-nowrap items-center gap-2.5 w-full 2xl:w-auto justify-between sm:justify-end">
        <SortOrderToggle
          :model-value="props.sortDir ?? 'desc'"
          @update:model-value="emit('update:sortDir', $event)"
        />
        <div class="relative w-full sm:w-56 shrink-0">
          <Search class="w-3.5 h-3.5 text-black/30 absolute left-3 top-1/2 -translate-y-1/2 pointer-events-none" />
          <input :value="searchQuery"
            @input="emit('update:searchQuery', ($event.target as HTMLInputElement).value.trim())"
            type="text" placeholder="Search contracts..."
            maxlength="100"
            class="w-full h-9 rounded-lg border border-black/10 bg-white pl-8.5 pr-3 text-sm placeholder:text-black/25 focus:border-brand-blue focus:outline-none focus:ring-2 focus:ring-brand-blue/15 transition" />
        </div>
      </div>
    </div>

    <!-- Active Filter Chips -->
    <div v-if="activeFilterChips.length > 0" class="flex flex-wrap items-center gap-2 px-6 py-2.5 border-b border-black/5 bg-black/[0.005]">
      <span class="text-[11px] font-semibold text-black/40 uppercase tracking-wider">Active Filters:</span>
      <div v-for="chip in activeFilterChips" :key="chip.key"
        class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded bg-black/5 border border-black/10 text-xs text-black/70 font-semibold">
        {{ chip.label }}
        <button @click="removeChip(chip.key)" class="text-black/40 hover:text-black shrink-0 transition-colors">
          <X class="w-3 h-3" />
        </button>
      </div>
      <button @click="clearAll" class="text-xs text-red-600 hover:text-red-700 font-semibold ml-2">
        Clear All
      </button>
    </div>

    <!-- Table -->
    <Table>
      <TableHeader class="bg-black/1.8">
        <TableRow class="border-b border-black/4 hover:bg-transparent">
          <TableHead class="text-[11px] font-semibold text-black/40 uppercase tracking-wider py-3 pl-4 sm:pl-6 min-w-[170px]">Contract</TableHead>
          <TableHead class="text-[11px] font-semibold text-black/40 uppercase tracking-wider py-3 whitespace-nowrap">Category</TableHead>
          <TableHead class="text-[11px] font-semibold text-black/40 uppercase tracking-wider py-3 whitespace-nowrap">Region</TableHead>
          <TableHead class="text-[11px] font-semibold text-black/40 uppercase tracking-wider py-3 whitespace-nowrap">End Date</TableHead>
          <TableHead class="text-[11px] font-semibold text-black/40 uppercase tracking-wider py-3 whitespace-nowrap">Remaining Time</TableHead>
          <TableHead class="text-[11px] font-semibold text-black/40 uppercase tracking-wider py-3 whitespace-nowrap">Contract State</TableHead>
          <TableHead class="text-[11px] font-semibold text-black/40 uppercase tracking-wider py-3 whitespace-nowrap">Status</TableHead>
          <TableHead class="text-[11px] font-semibold text-black/40 uppercase tracking-wider py-3 whitespace-nowrap">Sales Rep</TableHead>
          <TableHead class="w-12 py-3 pr-4 sm:pr-6" />
        </TableRow>
      </TableHeader>

      <TableBody>
        <template v-if="loading">
          <TableRow v-for="i in itemsPerPage" :key="i" class="border-b border-black/4 last:border-0">
            <TableCell class="py-4 pl-6">
              <div class="h-4 w-32 bg-black/5 animate-pulse rounded mb-1.5"></div>
              <div class="h-3 w-16 bg-black/5 animate-pulse rounded"></div>
            </TableCell>
            <TableCell class="py-4">
              <div class="h-4 w-24 bg-black/5 animate-pulse rounded"></div>
            </TableCell>
            <TableCell class="py-4">
              <div class="h-4 w-16 bg-black/5 animate-pulse rounded"></div>
            </TableCell>
            <TableCell class="py-4">
              <div class="h-4 w-20 bg-black/5 animate-pulse rounded mb-1.5"></div>
              <div class="h-3 w-28 bg-black/5 animate-pulse rounded"></div>
            </TableCell>
            <!-- Remaining Time -->
            <TableCell class="py-4">
              <div class="h-4 w-24 bg-black/5 animate-pulse rounded"></div>
            </TableCell>

            <!-- Contract State -->
            <TableCell class="py-4">
              <div class="h-5 w-24 bg-black/5 animate-pulse rounded-full"></div>
            </TableCell>
            <TableCell class="py-4">
              <div class="flex flex-col gap-1">
                <div class="h-5 w-20 bg-black/5 animate-pulse rounded-full"></div>
                <div class="h-5 w-20 bg-black/5 animate-pulse rounded-full"></div>
              </div>
            </TableCell>
            <TableCell class="py-4">
              <div class="flex items-center gap-2">
                <div class="w-7 h-7 rounded-full bg-black/5 animate-pulse shrink-0"></div>
                <div class="h-3 w-24 bg-black/5 animate-pulse rounded"></div>
              </div>
            </TableCell>
            <TableCell class="py-4 pr-4">
              <div class="h-8 w-8 bg-black/5 animate-pulse rounded ml-auto"></div>
            </TableCell>
          </TableRow>
        </template>
        <template v-else>
          <template v-for="(c, i) in paginated" :key="c.id">
            <TableRow v-if="showGroupHeaders && isGroupStart(i)"
              class="border-b border-black/4 bg-black/[0.02] hover:bg-black/[0.02]">
              <TableCell :colspan="9" class="py-2 pl-6">
                <div class="flex items-center gap-2">
                  <span class="w-1 h-3.5 rounded-full" :style="{ backgroundColor: groupMetaByKey[rowGroup(c)].hex }" />
                  <span class="text-[11px] font-semibold uppercase tracking-wider text-black/45">
                    {{ groupMetaByKey[rowGroup(c)].label }}
                  </span>
                  <span class="text-[10px] font-semibold text-black/35 bg-black/5 rounded px-1.5 py-0.5">
                    {{ counts[rowGroup(c)] }}
                  </span>
                </div>
              </TableCell>
            </TableRow>
            <TableRow
              class="border-b border-black/4 last:border-0 transition-colors hover:bg-black/1.2 cursor-pointer"
              @click="emit('openDetail', c)">

            <!-- Contract ID + Partner -->
            <TableCell class="py-4 pl-4 sm:pl-6">
              <div class="flex items-center gap-2">
                <p class="text-sm font-medium text-black leading-snug truncate max-w-[180px]"
                  :title="c.businessPartner">{{ c.businessPartner }}</p>
                <Flag
                  v-if="aiRiskAssessmentVisible && riskLevels[c.id]?.status === 'completed' && riskLevels[c.id]?.riskLevel"
                  class="w-3.5 h-3.5 shrink-0 fill-current"
                  :class="severityIconColor[riskLevels[c.id].riskLevel]"
                  :title="`AI Risk: ${severityLabel[riskLevels[c.id].riskLevel]}${riskLevels[c.id].findingsCount ? ` (${riskLevels[c.id].findingsCount} flagged clause${riskLevels[c.id].findingsCount === 1 ? '' : 's'})` : ''}`"
                />
              </div>
              <div class="flex items-center gap-2 mt-0.5 flex-wrap">
                <p class="text-xs font-mono text-black/40">{{ c.contractCode || c.id }}</p>
                <SourceSystemBadge
                  :source-system="c.sourceSystem"
                  :source-reference-id="c.sourceReferenceId"
                />
              </div>
            </TableCell>

            <!-- Category -->
            <TableCell class="py-4 text-sm text-black/60 whitespace-nowrap">{{ c.category }}</TableCell>

            <!-- Region -->
            <TableCell class="py-4 text-sm text-black/60 whitespace-nowrap">{{ c.region }}</TableCell>

            <!-- End Date -->
            <TableCell class="py-4 whitespace-nowrap">
              <p class="text-sm font-medium text-black">{{ fmtDate(c.endDate) }}</p>
              <p class="text-xs text-black/35 mt-0.5">from {{ fmtDate(c.startDate) }}</p>
            </TableCell>

            <!-- Remaining Time -->
            <TableCell class="py-4 text-sm text-black/60 whitespace-nowrap">{{ formatRemainingTime(c.endDate) }}</TableCell>

            <!-- Contract State -->
            <TableCell class="py-4">
              <ContractLifecycleBadge :status="contractLifecycle(c)" />
            </TableCell>

            <!-- Status -->
            <TableCell class="py-4" @click.stop>
              <div class="flex flex-col gap-1">
                <span class="text-xs font-medium px-2.5 py-0.5 rounded-full border whitespace-nowrap w-fit"
                  :class="approvalStatusBadge[c.approvalStatus]">
                  {{ c.approvalStatus }}
                </span>
                <ContractWorkflowStatusBadge
                  :workflow-status="c.workflowStatus"
                  :approval-status="c.approvalStatus"
                  :has-pending-approval-workflow="c.hasPendingApprovalWorkflow"
                  :has-category-workflow="c.hasCategoryWorkflow"
                />
              </div>
            </TableCell>

            <!-- Sales Rep -->
            <TableCell class="py-4" @click.stop>
              <div class="flex items-center gap-2">
                <div class="w-7 h-7 rounded-full flex items-center justify-center text-white text-[10px] font-bold shrink-0 select-none"
                  :style="{ backgroundColor: avatarColor(c.createdBy) }">
                  {{ initials(c.createdBy) }}
                </div>
                <span class="text-xs font-medium text-black/70 leading-snug truncate max-w-[110px]" :title="c.createdBy">{{ c.createdBy }}</span>
              </div>
            </TableCell>

            <!-- Actions -->
            <TableCell class="py-4 pr-4" @click.stop>
              <DropdownMenu>
                <DropdownMenuTrigger as-child>
                  <Button variant="ghost" size="icon"
                    class="h-8 w-8 text-black/60 hover:text-black hover:bg-black/5 data-[state=open]:bg-black/5 data-[state=open]:text-black">
                    <MoreHorizontal class="w-4 h-4" />
                  </Button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" class="w-44">
                  <DropdownMenuLabel class="text-xs font-semibold text-black/38 pb-1">Actions</DropdownMenuLabel>
                  <DropdownMenuSeparator />
                  <DropdownMenuItem @click="emit('openDetail', c)" class="gap-2.5 text-sm cursor-pointer">
                    <Eye class="w-3.5 h-3.5 text-black/40" /> {{ c.hasPendingApprovalWorkflow && c.approvalStatus === 'Pending' ? 'Review Approval' : 'View details' }}
                  </DropdownMenuItem>
                  <DropdownMenuItem v-if="hasPermission('cms.contracts.edit')" @click="router.push(`/manager/contracts/${c.id}?edit=1`)" class="gap-2.5 text-sm cursor-pointer">
                    <Pencil class="w-3.5 h-3.5 text-black/40" /> Edit contract
                  </DropdownMenuItem>
                  <template v-if="hasPermission('cms.contracts.approve') || hasPermission('cms.contracts.delete')">
                    <DropdownMenuSeparator />
                    <DropdownMenuItem v-if="hasPermission('cms.contracts.approve') && c.approvalStatus === 'Pending' && !c.hasPendingApprovalWorkflow" @click="emit('approve', c.id)"
                      class="gap-2.5 text-sm cursor-pointer text-emerald-600 focus:text-emerald-600 focus:bg-emerald-50">
                      <CheckCircle class="w-3.5 h-3.5" /> Approve
                    </DropdownMenuItem>
                    <DropdownMenuItem v-if="hasPermission('cms.contracts.delete')" @click="emit('delete', c.id)"
                      class="gap-2.5 text-sm cursor-pointer text-red-600 focus:text-red-600 focus:bg-red-50">
                      <Trash2 class="w-3.5 h-3.5" /> Delete
                    </DropdownMenuItem>
                  </template>
                </DropdownMenuContent>
              </DropdownMenu>
            </TableCell>
          </TableRow>
          </template>

          <TableRow v-if="paginated.length === 0">
            <TableCell colspan="9" class="text-center py-16">
              <p class="text-sm font-semibold text-black/28">No contracts found</p>
              <p class="text-xs text-black/20 mt-1">Try a different filter or search term</p>
            </TableCell>
          </TableRow>
        </template>
      </TableBody>
    </Table>

    <!-- Pagination -->
    <div class="flex justify-center px-6 py-4 border-t border-black/5">
      <TablePagination :current-page="currentPage" :total-items="totalItems !== undefined ? totalItems : filtered.length"
        :items-per-page="itemsPerPage" :current-page-items-count="paginated.length" @update:current-page="emit('update:currentPage', $event)" />
    </div>

  </div>
</template>
