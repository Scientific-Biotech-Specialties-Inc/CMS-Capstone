<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { AlertTriangle, Check, CheckSquare, Loader2, RefreshCw, Search } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useWorkflowBuilder } from '@/composables/useWorkflowBuilder'
import type { AffectedWorkflowContract, RestartScope } from '@/types/workflow'

const props = defineProps<{
  open: boolean
  contractTypeId: number
  contractTypeName: string
  actionLabel: string
  saving?: boolean
}>()

const emit = defineEmits<{
  'update:open': [val: boolean]
  confirm: [payload: { edit_remark: string; restart_scope: RestartScope; restart_contract_ids: number[] }]
}>()

const { fetchAffectedContracts } = useWorkflowBuilder()

const step = ref<'configure' | 'confirm'>('configure')
const loadingContracts = ref(false)
const contracts = ref<AffectedWorkflowContract[]>([])
const completedCount = ref(0)
const loadError = ref('')

const scope = ref<RestartScope>('none')
const selectedIds = ref<number[]>([])
const search = ref('')
const remark = ref('')
const formError = ref('')

watch(
  () => props.open,
  async (isOpen) => {
    if (!isOpen) return
    step.value = 'configure'
    scope.value = 'none'
    selectedIds.value = []
    search.value = ''
    remark.value = ''
    formError.value = ''
    loadError.value = ''
    loadingContracts.value = true
    try {
      const res = await fetchAffectedContracts(props.contractTypeId)
      contracts.value = res.contracts ?? []
      completedCount.value = res.approved_or_completed_count ?? 0
    } catch (err) {
      contracts.value = []
      loadError.value = err instanceof Error ? err.message : 'Could not load active contracts.'
    } finally {
      loadingContracts.value = false
    }
  },
)

const filteredContracts = computed(() => {
  const q = search.value.trim().toLowerCase()
  if (!q) return contracts.value
  return contracts.value.filter(
    c => c.contract_id.toLowerCase().includes(q)
      || c.bp_name.toLowerCase().includes(q)
      || c.current_step_roles.some(r => r.toLowerCase().includes(q)),
  )
})

const selectedContracts = computed(() =>
  contracts.value.filter(c => selectedIds.value.includes(c.contract_db_id)),
)

function statusLabel(status: AffectedWorkflowContract['instance_status']): string {
  if (status === 'revisions_required') return 'Revisions Required'
  if (status === 'legacy_pending') return 'Manager Approval'
  return 'In Progress'
}

function toggleContract(id: number) {
  if (selectedIds.value.includes(id)) {
    selectedIds.value = selectedIds.value.filter(v => v !== id)
  } else {
    selectedIds.value = [...selectedIds.value, id]
  }
}

function selectAllFiltered() {
  const merged = new Set([...selectedIds.value, ...filteredContracts.value.map(c => c.contract_db_id)])
  selectedIds.value = Array.from(merged)
}

function goToConfirm() {
  formError.value = ''
  if (remark.value.trim().length < 5) {
    formError.value = 'Enter an audit remark of at least 5 characters.'
    return
  }
  if (scope.value === 'selected_contracts' && selectedIds.value.length === 0) {
    formError.value = 'Select at least one contract to restart, or choose another option.'
    return
  }
  step.value = 'confirm'
}

function finalize() {
  emit('confirm', {
    edit_remark: remark.value.trim(),
    restart_scope: contracts.value.length === 0 ? 'none' : scope.value,
    restart_contract_ids: scope.value === 'selected_contracts' ? selectedIds.value : [],
  })
}
</script>

<template>
  <Dialog :open="open" @update:open="val => { if (!val && !saving) emit('update:open', false) }">
    <DialogContent class="max-w-xl rounded-2xl p-6 max-h-[90vh] overflow-y-auto gap-4">
      <template v-if="step === 'configure'">
        <DialogHeader class="text-center">
          <div class="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-brand-navy/8 text-brand-navy">
            <RefreshCw class="h-6 w-6" />
          </div>
          <DialogTitle class="text-center text-lg font-bold text-slate-900">
            {{ actionLabel }} · {{ contractTypeName }}
          </DialogTitle>
          <DialogDescription class="mt-1 text-center font-montserrat text-xs text-slate-500">
            Record an audit remark and decide whether ongoing contracts should restart from Step 1.
          </DialogDescription>
        </DialogHeader>

        <div v-if="loadingContracts" class="space-y-2">
          <div v-for="i in 3" :key="i" class="h-12 animate-pulse rounded-xl bg-slate-100" />
        </div>

        <div v-else class="space-y-4 text-left">
          <div v-if="loadError" class="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-700">
            {{ loadError }}
          </div>

          <div v-if="contracts.length > 0" class="space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-2 rounded-xl border border-amber-200 bg-amber-50/70 px-4 py-3 text-xs text-amber-900">
              <span class="flex items-center gap-2 font-semibold">
                <AlertTriangle class="h-4 w-4 text-amber-600 shrink-0" />
                {{ contracts.length }} ongoing contract(s) affected
              </span>
              <span v-if="completedCount > 0" class="font-montserrat text-[11px] text-amber-800">
                {{ completedCount }} completed untouched
              </span>
            </div>

            <div class="space-y-2">
              <button
                type="button"
                class="w-full rounded-xl border p-3.5 text-left transition-all"
                :class="scope === 'none'
                  ? 'border-brand-navy bg-brand-navy/[0.04] ring-1 ring-brand-navy/20'
                  : 'border-slate-200 bg-white hover:border-slate-300 hover:bg-slate-50/60'"
                @click="scope = 'none'"
              >
                <div class="flex items-start gap-3">
                  <span
                    class="mt-0.5 flex h-4 w-4 shrink-0 items-center justify-center rounded-full border-2 transition-colors"
                    :class="scope === 'none' ? 'border-brand-navy' : 'border-slate-300'"
                  >
                    <span v-if="scope === 'none'" class="h-2 w-2 rounded-full bg-brand-navy" />
                  </span>
                  <div class="min-w-0">
                    <p class="text-xs font-semibold text-slate-900">Keep ongoing contracts on their current version</p>
                    <p class="mt-0.5 font-montserrat text-[11px] text-slate-500">Only newly submitted contracts use this updated workflow.</p>
                  </div>
                </div>
              </button>

              <button
                type="button"
                class="w-full rounded-xl border p-3.5 text-left transition-all"
                :class="scope === 'selected_contracts'
                  ? 'border-brand-navy bg-brand-navy/[0.04] ring-1 ring-brand-navy/20'
                  : 'border-slate-200 bg-white hover:border-slate-300 hover:bg-slate-50/60'"
                @click="scope = 'selected_contracts'"
              >
                <div class="flex items-start gap-3">
                  <span
                    class="mt-0.5 flex h-4 w-4 shrink-0 items-center justify-center rounded-full border-2 transition-colors"
                    :class="scope === 'selected_contracts' ? 'border-brand-navy' : 'border-slate-300'"
                  >
                    <span v-if="scope === 'selected_contracts'" class="h-2 w-2 rounded-full bg-brand-navy" />
                  </span>
                  <div class="min-w-0">
                    <p class="text-xs font-semibold text-slate-900">Choose specific contract(s) to restart from Step 1</p>
                    <p class="mt-0.5 font-montserrat text-[11px] text-slate-500">Supersedes open approval tasks only for selected contracts.</p>
                  </div>
                </div>
              </button>

              <button
                type="button"
                class="w-full rounded-xl border p-3.5 text-left transition-all"
                :class="scope === 'all_in_progress'
                  ? 'border-brand-navy bg-brand-navy/[0.04] ring-1 ring-brand-navy/20'
                  : 'border-slate-200 bg-white hover:border-slate-300 hover:bg-slate-50/60'"
                @click="scope = 'all_in_progress'"
              >
                <div class="flex items-start gap-3">
                  <span
                    class="mt-0.5 flex h-4 w-4 shrink-0 items-center justify-center rounded-full border-2 transition-colors"
                    :class="scope === 'all_in_progress' ? 'border-brand-navy' : 'border-slate-300'"
                  >
                    <span v-if="scope === 'all_in_progress'" class="h-2 w-2 rounded-full bg-brand-navy" />
                  </span>
                  <div class="min-w-0">
                    <p class="text-xs font-semibold text-slate-900">Restart all {{ contracts.length }} ongoing contract(s)</p>
                    <p class="mt-0.5 font-montserrat text-[11px] text-slate-500">Every unfinished contract of this type starts cleanly at Step 1.</p>
                  </div>
                </div>
              </button>
            </div>

            <div v-if="scope === 'selected_contracts'" class="rounded-xl border border-slate-200 bg-slate-50/60 p-3 space-y-2.5">
              <div class="flex flex-wrap items-center gap-2">
                <div class="relative flex-1 min-w-[180px]">
                  <Search class="h-3.5 w-3.5 text-slate-400 absolute left-3 top-1/2 -translate-y-1/2" />
                  <input
                    v-model="search"
                    type="text"
                    placeholder="Search ID, partner, or role..."
                    class="h-9 w-full rounded-lg border border-slate-200 bg-white pl-8 pr-3 text-xs focus-visible:outline-2 focus-visible:outline-brand-blue"
                  />
                </div>
                <span class="rounded-full bg-brand-navy/10 px-2.5 py-1 text-[11px] font-semibold text-brand-navy tabular-nums">
                  {{ selectedIds.length }} / {{ contracts.length }} selected
                </span>
                <Button type="button" variant="outline" size="sm" class="h-8 text-xs" @click="selectAllFiltered">
                  Select All
                </Button>
                <Button type="button" variant="ghost" size="sm" class="h-8 text-xs" @click="selectedIds = []">
                  Clear
                </Button>
              </div>

              <div v-if="filteredContracts.length === 0" class="py-6 text-center text-xs text-slate-400">
                No ongoing contracts match your search.
              </div>
              <div v-else class="max-h-56 overflow-y-auto space-y-1.5 pr-1">
                <button
                  v-for="c in filteredContracts"
                  :key="c.contract_db_id"
                  type="button"
                  class="flex w-full items-center gap-3 rounded-lg border p-3 text-left transition-all"
                  :class="selectedIds.includes(c.contract_db_id)
                    ? 'border-brand-navy bg-brand-navy/[0.05]'
                    : 'border-slate-200 bg-white hover:border-slate-300'"
                  @click="toggleContract(c.contract_db_id)"
                >
                  <span
                    class="flex h-4 w-4 shrink-0 items-center justify-center rounded border transition-colors"
                    :class="selectedIds.includes(c.contract_db_id)
                      ? 'border-brand-navy bg-brand-navy text-white'
                      : 'border-slate-300 bg-white'"
                  >
                    <Check v-if="selectedIds.includes(c.contract_db_id)" class="h-3 w-3" />
                  </span>
                  <div class="min-w-0 flex-1">
                    <div class="flex flex-wrap items-center gap-2">
                      <span class="font-mono text-xs font-semibold text-slate-900">{{ c.contract_id }}</span>
                      <span class="truncate text-xs font-medium text-slate-700">{{ c.bp_name }}</span>
                    </div>
                    <div class="mt-1 flex flex-wrap items-center gap-2 text-[11px] text-slate-500 font-montserrat">
                      <span class="rounded-full border border-slate-200 bg-slate-50 px-2 py-0.5 text-[10px] font-semibold text-slate-600">
                        {{ statusLabel(c.instance_status) }}
                      </span>
                      <span v-if="c.run_number > 0">Run #{{ c.run_number }}</span>
                      <span>Waiting on {{ c.current_step_roles.join(', ') || 'Approver' }}</span>
                    </div>
                  </div>
                </button>
              </div>
            </div>
          </div>

          <p v-else class="rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs text-slate-600">
            No ongoing contracts currently need restarting.
            <span v-if="completedCount > 0">{{ completedCount }} already-approved contract(s) remain untouched.</span>
          </p>

          <div class="space-y-1.5">
            <label class="text-xs font-semibold text-slate-700">
              Edit Remark / Audit Reason <span class="text-red-500">*</span>
            </label>
            <textarea
              v-model="remark"
              rows="3"
              required
              minlength="5"
              maxlength="500"
              placeholder="Explain why this workflow is being edited or activated..."
              class="w-full rounded-lg border border-slate-200 p-3 text-sm focus-visible:outline-2 focus-visible:outline-brand-blue"
            />
          </div>

          <p v-if="formError" role="alert" class="text-xs text-red-600">{{ formError }}</p>

          <div class="flex justify-end gap-2 pt-2">
            <Button type="button" variant="outline" @click="emit('update:open', false)">Cancel</Button>
            <Button type="button" class="bg-brand-navy hover:bg-brand-dark text-white" @click="goToConfirm">
              Continue
            </Button>
          </div>
        </div>
      </template>

      <template v-else>
        <DialogHeader class="text-center">
          <div class="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-amber-50 text-amber-600">
            <AlertTriangle class="h-6 w-6" />
          </div>
          <DialogTitle class="text-center text-lg font-bold text-slate-900">Confirm Activation</DialogTitle>
          <DialogDescription class="mt-1 text-center font-montserrat text-xs text-slate-500">
            Review the summary below before saving changes to {{ contractTypeName }}.
          </DialogDescription>
        </DialogHeader>

        <div class="space-y-3 rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs text-slate-700 text-left">
          <div class="flex items-start gap-2.5">
            <CheckSquare class="h-4 w-4 text-brand-navy shrink-0 mt-0.5" />
            <div class="min-w-0 flex-1 space-y-2">
              <p>
                <strong>Contract Restart:</strong>
                <span v-if="contracts.length === 0 || scope === 'none'"> None (new contracts only)</span>
                <span v-else-if="scope === 'all_in_progress'"> All {{ contracts.length }} ongoing contract(s) restart from Step 1</span>
                <span v-else> {{ selectedContracts.length }} selected contract(s) restart from Step 1</span>
              </p>
              <div v-if="scope === 'selected_contracts' && selectedContracts.length > 0" class="flex flex-wrap gap-1.5">
                <span
                  v-for="c in selectedContracts"
                  :key="c.contract_db_id"
                  class="inline-flex items-center gap-1 rounded-full border border-brand-navy/20 bg-white px-2.5 py-0.5 text-[11px] font-medium text-brand-navy"
                >
                  <span class="font-mono font-semibold">{{ c.contract_id }}</span>
                  <span class="text-slate-500">· {{ c.bp_name }}</span>
                </span>
              </div>
            </div>
          </div>
          <div class="pt-2 border-t border-slate-200">
            <strong>Audit Remark:</strong> "{{ remark.trim() }}"
          </div>
        </div>

        <div class="flex justify-end gap-2 pt-2">
          <Button type="button" variant="outline" :disabled="saving" @click="step = 'configure'">Go Back</Button>
          <Button type="button" :disabled="saving" class="bg-brand-navy hover:bg-brand-dark text-white" @click="finalize">
            <Loader2 v-if="saving" class="h-4 w-4 mr-1.5 animate-spin" />
            Yes, Confirm &amp; {{ actionLabel }}
          </Button>
        </div>
      </template>
    </DialogContent>
  </Dialog>
</template>
