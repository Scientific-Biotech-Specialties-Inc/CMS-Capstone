<script setup lang="ts">
import { computed, ref, watch } from 'vue'
import { AlertTriangle, CheckSquare, Loader2, RefreshCw, Search } from 'lucide-vue-next'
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
    c => c.contract_id.toLowerCase().includes(q) || c.bp_name.toLowerCase().includes(q),
  )
})

const selectedContractLabels = computed(() =>
  contracts.value
    .filter(c => selectedIds.value.includes(c.contract_db_id))
    .map(c => `${c.contract_id} (${c.bp_name})`),
)

function toggleContract(id: number) {
  if (selectedIds.value.includes(id)) {
    selectedIds.value = selectedIds.value.filter(v => v !== id)
  } else {
    selectedIds.value = [...selectedIds.value, id]
  }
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
    <DialogContent class="max-w-lg rounded-2xl p-6 max-h-[90vh] overflow-y-auto">
      <template v-if="step === 'configure'">
        <DialogHeader>
          <DialogTitle class="text-lg font-bold text-slate-900">{{ actionLabel }} · {{ contractTypeName }}</DialogTitle>
          <DialogDescription class="font-montserrat text-xs text-slate-600">
            Record an audit remark and choose whether active contracts should restart from Step 1 of this workflow.
          </DialogDescription>
        </DialogHeader>

        <div v-if="loadingContracts" class="mt-4 space-y-2">
          <div v-for="i in 3" :key="i" class="h-10 animate-pulse rounded-lg bg-slate-100" />
        </div>

        <div v-else class="mt-4 space-y-4">
          <div v-if="loadError" class="rounded-lg border border-red-200 bg-red-50 p-3 text-xs text-red-700">
            {{ loadError }}
          </div>

          <div v-if="contracts.length > 0" class="space-y-2 rounded-xl border border-slate-200 bg-slate-50/70 p-3.5">
            <p class="text-xs font-semibold text-slate-800 flex items-center gap-1.5">
              <RefreshCw class="h-3.5 w-3.5 text-brand-navy" />
              {{ contracts.length }} in-progress contract(s) found for {{ contractTypeName }}
            </p>

            <div class="space-y-1.5 text-xs">
              <label class="flex items-start gap-2 rounded-lg p-2 cursor-pointer hover:bg-white">
                <input v-model="scope" type="radio" value="none" class="mt-0.5" />
                <span>
                  <strong class="text-slate-800">Keep active contracts on current version</strong>
                  <span class="block text-slate-500">Only newly submitted contracts use this updated workflow.</span>
                </span>
              </label>

              <label class="flex items-start gap-2 rounded-lg p-2 cursor-pointer hover:bg-white">
                <input v-model="scope" type="radio" value="selected_contracts" class="mt-0.5" />
                <span>
                  <strong class="text-slate-800">Pick specific contract(s) to restart from Step 1</strong>
                  <span class="block text-slate-500">Supersedes current open approvals for selected contracts only.</span>
                </span>
              </label>

              <label class="flex items-start gap-2 rounded-lg p-2 cursor-pointer hover:bg-white">
                <input v-model="scope" type="radio" value="all_in_progress" class="mt-0.5" />
                <span>
                  <strong class="text-slate-800">Restart all {{ contracts.length }} active contract(s) of this type</strong>
                  <span class="block text-slate-500">All unfinished contracts start cleanly on Step 1 of this version.</span>
                </span>
              </label>
            </div>

            <div v-if="scope === 'selected_contracts'" class="mt-2 space-y-2 rounded-lg border border-slate-200 bg-white p-2.5">
              <div class="flex items-center justify-between gap-2">
                <div class="relative flex-1">
                  <Search class="h-3.5 w-3.5 text-slate-400 absolute left-2.5 top-2.5" />
                  <input
                    v-model="search"
                    type="text"
                    placeholder="Filter contracts..."
                    class="h-8 w-full rounded-md border border-slate-200 pl-8 pr-2 text-xs"
                  />
                </div>
                <Button type="button" variant="outline" size="sm" class="h-8 text-xs" @click="selectedIds = contracts.map(c => c.contract_db_id)">
                  Select All
                </Button>
                <Button type="button" variant="ghost" size="sm" class="h-8 text-xs" @click="selectedIds = []">
                  Clear
                </Button>
              </div>

              <div class="max-h-40 overflow-y-auto divide-y divide-slate-100">
                <label
                  v-for="c in filteredContracts"
                  :key="c.contract_db_id"
                  class="flex items-center gap-2.5 py-2 px-1 text-xs cursor-pointer hover:bg-slate-50"
                >
                  <input
                    type="checkbox"
                    :checked="selectedIds.includes(c.contract_db_id)"
                    @change="toggleContract(c.contract_db_id)"
                  />
                  <span class="min-w-0 flex-1">
                    <span class="font-semibold text-slate-800">{{ c.contract_id }}</span> · {{ c.bp_name }}
                    <span class="block text-[11px] text-slate-500">
                      Run #{{ c.run_number }} · Waiting on {{ c.current_step_roles.join(', ') || 'Approver' }}
                    </span>
                  </span>
                </label>
              </div>
            </div>
          </div>

          <p v-else class="rounded-lg border border-slate-200 bg-slate-50 p-3 text-xs text-slate-600">
            No unfinished contracts currently need restarting.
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
              class="w-full rounded-lg border border-slate-200 p-2.5 text-sm focus-visible:outline-2 focus-visible:outline-brand-blue"
            />
          </div>

          <p v-if="formError" role="alert" class="text-xs text-red-600">{{ formError }}</p>

          <div class="flex justify-end gap-2 pt-1">
            <Button type="button" variant="outline" @click="emit('update:open', false)">Cancel</Button>
            <Button type="button" class="bg-brand-navy hover:bg-brand-dark text-white" @click="goToConfirm">
              Continue
            </Button>
          </div>
        </div>
      </template>

      <template v-else>
        <DialogHeader>
          <div class="mb-3 flex h-11 w-11 items-center justify-center rounded-full bg-amber-50 text-amber-600">
            <AlertTriangle class="h-5 w-5" />
          </div>
          <DialogTitle class="text-lg font-bold text-slate-900">Are you sure?</DialogTitle>
          <DialogDescription class="font-montserrat text-xs text-slate-600">
            Review the summary below before saving changes to {{ contractTypeName }}.
          </DialogDescription>
        </DialogHeader>

        <div class="mt-3 space-y-2.5 rounded-xl border border-slate-200 bg-slate-50 p-3.5 text-xs text-slate-700">
          <div class="flex items-start gap-2">
            <CheckSquare class="h-4 w-4 text-brand-navy shrink-0 mt-0.5" />
            <div>
              <strong>Contract Restart:</strong>
              <span v-if="contracts.length === 0 || scope === 'none'"> None (new contracts only)</span>
              <span v-else-if="scope === 'all_in_progress'"> All {{ contracts.length }} active contract(s) restart from Step 1</span>
              <span v-else> {{ selectedContractLabels.length }} selected contract(s) restart from Step 1: {{ selectedContractLabels.join(', ') }}</span>
            </div>
          </div>
          <div>
            <strong>Audit Remark:</strong> "{{ remark.trim() }}"
          </div>
        </div>

        <div class="mt-4 flex justify-end gap-2">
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
