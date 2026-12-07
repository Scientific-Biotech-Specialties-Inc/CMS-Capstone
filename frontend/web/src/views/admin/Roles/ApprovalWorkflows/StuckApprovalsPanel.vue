<script setup lang="ts">
import { onMounted, reactive, ref } from 'vue'
import { AlertTriangle, CheckCircle2, Loader2, MoreHorizontal, Pencil, RefreshCw, RotateCcw, ShieldCheck, UserCheck, Users } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import {
  DropdownMenu,
  DropdownMenuContent,
  DropdownMenuItem,
  DropdownMenuLabel,
  DropdownMenuSeparator,
  DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu'
import { useToast } from '@/composables/useToast'
import { useApprovalCoverage } from '@/composables/useApprovalCoverage'
import { useWorkflowBuilder } from '@/composables/useWorkflowBuilder'
import WorkflowRemarkDialog from './WorkflowRemarkDialog.vue'
import type { StuckApprovalTask } from '@/types/workflow'

const emit = defineEmits<{
  updated: []
  editWorkflow: [contractTypeId: number]
}>()

const { success, error: toastError } = useToast()
const { restartContractWorkflow } = useWorkflowBuilder()
const {
  stuckTasks,
  users,
  loadingStuck,
  saving,
  error,
  fetchStuckTasks,
  fetchUsers,
  reassignTask,
  overrideTask,
  createProxyDelegation,
} = useApprovalCoverage()

type ActionKind = 'reassign' | 'override' | 'proxy'
const activeTask = ref<StuckApprovalTask | null>(null)
const actionKind = ref<ActionKind | null>(null)
const restartTarget = ref<StuckApprovalTask | null>(null)
const restarting = ref(false)

const form = reactive({
  userId: '' as number | '',
  decision: 'approved' as 'approved' | 'rejected',
  reason: '',
  startDate: new Date().toISOString().slice(0, 10),
  endDate: new Date(Date.now() + 7 * 86400000).toISOString().slice(0, 10),
})

function openAction(task: StuckApprovalTask, kind: ActionKind) {
  activeTask.value = task
  actionKind.value = kind
  form.userId = ''
  form.decision = 'approved'
  form.reason = ''
}

function closeAction() {
  activeTask.value = null
  actionKind.value = null
}

function reasonBadge(reason: StuckApprovalTask['stuck_reason']) {
  if (reason === 'empty_role') return { label: 'Empty Role', cls: 'bg-amber-50 text-amber-700 border-amber-200' }
  if (reason === 'escalated') return { label: 'Escalated', cls: 'bg-red-50 text-red-700 border-red-200' }
  return { label: 'Waiting 48h+', cls: 'bg-slate-100 text-slate-700 border-slate-200' }
}

async function refresh() {
  await Promise.all([fetchStuckTasks(), fetchUsers()])
  emit('updated')
}

async function handleSubmit() {
  if (!activeTask.value || !actionKind.value) return
  if (form.reason.trim().length < 5) {
    toastError('Reason required', 'Enter at least 5 characters explaining the coverage action.')
    return
  }

  try {
    if (actionKind.value === 'reassign') {
      if (!form.userId) return
      await reassignTask(activeTask.value.contract_id, activeTask.value.task_id, Number(form.userId), form.reason.trim())
      success('Backup assigned', 'Task reassigned for this contract without editing the workflow.')
    } else if (actionKind.value === 'override') {
      await overrideTask(activeTask.value.contract_id, activeTask.value.task_id, form.decision, form.reason.trim())
      success('Override recorded', `Task marked ${form.decision}.`)
    } else {
      if (!form.userId) return
      await createProxyDelegation({
        role_id: activeTask.value.auth_role_id,
        delegate_user_id: Number(form.userId),
        start_date: form.startDate,
        end_date: form.endDate,
        reason: form.reason.trim(),
      })
      success('Proxy coverage active', `Temporary ${activeTask.value.role_name} coverage granted.`)
    }
    closeAction()
    await refresh()
  } catch (err: any) {
    toastError('Action failed', err?.message ?? 'Could not complete coverage action.')
  }
}

async function handleRestartContract(reason: string) {
  if (!restartTarget.value) return
  restarting.value = true
  try {
    const res = await restartContractWorkflow(restartTarget.value.contract_id, reason)
    success('Contract workflow restarted', `Started Run #${res.run_number} from Step 1.`)
    restartTarget.value = null
    await refresh()
  } catch (err: unknown) {
    toastError('Restart failed', err instanceof Error ? err.message : 'Could not restart contract workflow.')
  } finally {
    restarting.value = false
  }
}

onMounted(refresh)
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h3 class="text-sm font-semibold text-slate-800">Stuck Approvals &amp; Missing Manager Coverage</h3>
        <p class="mt-1 font-montserrat text-xs text-slate-500">
          Resolve on-hold, escalated, or stalled contract approvals via one-time reassignment, proxy role coverage, or direct override.
        </p>
      </div>
      <Button variant="outline" size="sm" :disabled="loadingStuck" @click="refresh">
        <RefreshCw class="w-4 h-4 mr-1.5" :class="{ 'animate-spin': loadingStuck }" />
        Re-check Holders
      </Button>
    </div>

    <div v-if="loadingStuck" class="space-y-2 rounded-xl border border-slate-200 bg-white p-4">
      <div v-for="i in 3" :key="i" class="h-14 animate-pulse rounded-lg bg-slate-100" />
    </div>

    <div v-else-if="error" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
      {{ error }}
    </div>

    <div v-else-if="!stuckTasks.length" class="rounded-xl border border-slate-200 bg-white p-8 text-center">
      <CheckCircle2 class="w-8 h-8 text-emerald-500 mx-auto mb-2" />
      <p class="text-sm font-semibold text-slate-800">No stuck approvals</p>
      <p class="text-xs text-slate-500 mt-1">All active approval steps currently have holders and no unresolved escalations.</p>
    </div>

    <div v-else class="divide-y divide-slate-200 rounded-xl border border-slate-200 bg-white">
      <div v-for="task in stuckTasks" :key="task.task_id" class="p-4 flex items-start sm:items-center justify-between gap-4">
        <div class="min-w-0 flex-1 space-y-1">
          <div class="flex flex-wrap items-center gap-2">
            <span class="font-semibold text-sm text-slate-800 break-words">{{ task.bp_name }}</span>
            <span class="text-xs font-mono text-slate-400">{{ task.contract_id }}</span>
            <span class="inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-xs font-semibold shrink-0" :class="reasonBadge(task.stuck_reason).cls">
              <AlertTriangle class="w-3 h-3" />
              {{ reasonBadge(task.stuck_reason).label }}
            </span>
          </div>
          <p class="text-xs text-slate-600">
            Waiting on <strong class="text-slate-800">{{ task.role_name }}</strong> · {{ task.waiting_hours }}h elapsed
            <span v-if="task.escalation_reason" class="text-red-600"> · Escalation: {{ task.escalation_reason }}</span>
          </p>
        </div>

        <div class="shrink-0">
          <DropdownMenu>
            <DropdownMenuTrigger as-child>
              <Button
                variant="ghost"
                size="icon"
                :aria-label="`Actions for ${task.bp_name}`"
                class="h-8 w-8 rounded-lg text-slate-600 hover:text-slate-900 hover:bg-slate-100 data-[state=open]:bg-slate-100 data-[state=open]:text-slate-900"
              >
                <MoreHorizontal class="w-4 h-4" />
              </Button>
            </DropdownMenuTrigger>
            <DropdownMenuContent align="end" class="w-48">
              <DropdownMenuLabel class="text-xs font-semibold text-slate-400 pb-1">Actions</DropdownMenuLabel>
              <DropdownMenuSeparator />
              <DropdownMenuItem @select="openAction(task, 'reassign')" class="gap-2.5 text-sm cursor-pointer">
                <UserCheck class="w-4 h-4 text-slate-400" /> Reassign Task
              </DropdownMenuItem>
              <DropdownMenuItem @select="openAction(task, 'proxy')" class="gap-2.5 text-sm cursor-pointer">
                <Users class="w-4 h-4 text-slate-400" /> Assign Proxy Role
              </DropdownMenuItem>
              <DropdownMenuItem @select="restartTarget = task" class="gap-2.5 text-sm cursor-pointer">
                <RotateCcw class="w-4 h-4 text-slate-400" /> Restart Contract
              </DropdownMenuItem>
              <DropdownMenuItem
                v-if="task.contract_type_id"
                @select="emit('editWorkflow', task.contract_type_id)"
                class="gap-2.5 text-sm cursor-pointer"
              >
                <Pencil class="w-4 h-4 text-slate-400" /> Edit Workflow
              </DropdownMenuItem>
              <DropdownMenuSeparator />
              <DropdownMenuItem
                @select="openAction(task, 'override')"
                class="gap-2.5 text-sm cursor-pointer font-medium text-brand-navy focus:text-brand-navy focus:bg-brand-navy/5"
              >
                <ShieldCheck class="w-4 h-4 text-brand-navy" /> Override
              </DropdownMenuItem>
            </DropdownMenuContent>
          </DropdownMenu>
        </div>
      </div>
    </div>

    <Dialog :open="activeTask !== null" @update:open="val => { if (!val && !saving) closeAction() }">
      <DialogContent v-if="activeTask" class="rounded-2xl p-6 max-w-md">
        <DialogHeader>
          <DialogTitle class="text-lg font-bold text-slate-800">
            {{ actionKind === 'reassign' ? 'Reassign Approval Task' : actionKind === 'proxy' ? 'Assign Proxy Role Coverage' : 'Admin Approval Override' }}
          </DialogTitle>
          <DialogDescription class="text-xs text-slate-500">
            {{ activeTask.bp_name }} ({{ activeTask.role_name }})
          </DialogDescription>
        </DialogHeader>

        <form class="space-y-4 mt-2" @submit.prevent="handleSubmit">
          <div v-if="actionKind === 'reassign' || actionKind === 'proxy'" class="space-y-1.5">
            <label class="text-xs font-semibold text-slate-700">Backup Reviewer</label>
            <select v-model="form.userId" required class="w-full h-10 rounded-lg border border-slate-200 px-3 text-sm bg-white">
              <option value="" disabled>Select active user</option>
              <option v-for="u in users" :key="u.id" :value="u.id">
                {{ `${u.first_name} ${u.last_name}`.trim() || u.email }} ({{ u.role || 'User' }})
              </option>
            </select>
          </div>

          <div v-if="actionKind === 'proxy'" class="grid grid-cols-2 gap-3">
            <div class="space-y-1.5">
              <label class="text-xs font-semibold text-slate-700">Start Date</label>
              <input v-model="form.startDate" type="date" required class="w-full h-10 rounded-lg border border-slate-200 px-3 text-sm" />
            </div>
            <div class="space-y-1.5">
              <label class="text-xs font-semibold text-slate-700">End Date</label>
              <input v-model="form.endDate" type="date" required class="w-full h-10 rounded-lg border border-slate-200 px-3 text-sm" />
            </div>
          </div>

          <div v-if="actionKind === 'override'" class="space-y-1.5">
            <label class="text-xs font-semibold text-slate-700">Override Decision</label>
            <div class="flex gap-2">
              <button type="button" class="flex-1 h-9 rounded-lg border text-xs font-semibold"
                :class="form.decision === 'approved' ? 'border-emerald-600 bg-emerald-50 text-emerald-700' : 'border-slate-200 text-slate-600'"
                @click="form.decision = 'approved'">
                Approve
              </button>
              <button type="button" class="flex-1 h-9 rounded-lg border text-xs font-semibold"
                :class="form.decision === 'rejected' ? 'border-red-600 bg-red-50 text-red-700' : 'border-slate-200 text-slate-600'"
                @click="form.decision = 'rejected'">
                Reject
              </button>
            </div>
          </div>

          <div class="space-y-1.5">
            <label class="text-xs font-semibold text-slate-700">Reason / Remark <span class="text-red-500">*</span></label>
            <textarea v-model="form.reason" rows="3" required minlength="5" maxlength="500"
              placeholder="Explain why coverage or override is needed..."
              class="w-full rounded-lg border border-slate-200 p-2.5 text-sm" />
          </div>

          <div class="flex justify-end gap-2">
            <Button type="button" variant="outline" :disabled="saving" @click="closeAction">Cancel</Button>
            <Button type="submit" :disabled="saving" class="bg-brand-navy hover:bg-brand-dark text-white">
              <Loader2 v-if="saving" class="w-4 h-4 mr-1.5 animate-spin" />
              Confirm
            </Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>

    <WorkflowRemarkDialog
      :open="restartTarget !== null"
      :title="`Restart Workflow · ${restartTarget?.contract_id ?? ''}`"
      description="Supersedes the current stuck run and restarts this contract from Step 1 of its active workflow."
      confirm-label="Yes, Restart Contract"
      :loading="restarting"
      @update:open="val => { if (!val && !restarting) restartTarget = null }"
      @confirm="handleRestartContract"
    />
  </div>
</template>
