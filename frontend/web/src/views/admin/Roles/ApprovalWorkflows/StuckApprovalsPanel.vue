<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { AlertTriangle, CheckCircle2, MoreHorizontal, Pencil, RefreshCw, RotateCcw, ShieldCheck, UserCheck, Users } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from '@/components/ui/table'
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
import StuckApprovalActionDialogs, { type StuckActionKind } from './StuckApprovalActionDialogs.vue'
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

const activeTask = ref<StuckApprovalTask | null>(null)
const actionKind = ref<StuckActionKind | null>(null)
const restartTarget = ref<StuckApprovalTask | null>(null)
const restarting = ref(false)

function openAction(task: StuckApprovalTask, kind: StuckActionKind) {
  activeTask.value = task
  actionKind.value = kind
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

async function handleSubmit(payload: { userId?: number; decision: 'approved' | 'rejected'; reason: string; startDate: string; endDate: string }) {
  if (!activeTask.value || !actionKind.value) return
  if (payload.reason.length < 5) {
    toastError('Reason required', 'Enter at least 5 characters explaining the coverage action.')
    return
  }

  try {
    if (actionKind.value === 'reassign') {
      if (!payload.userId) return
      await reassignTask(activeTask.value.contract_id, activeTask.value.task_id, payload.userId, payload.reason)
      success('Backup assigned', 'Task reassigned for this contract without editing the workflow.')
    } else if (actionKind.value === 'override') {
      await overrideTask(activeTask.value.contract_id, activeTask.value.task_id, payload.decision, payload.reason)
      success('Override recorded', `Task marked ${payload.decision}.`)
    } else {
      if (!payload.userId) return
      await createProxyDelegation({
        role_id: activeTask.value.auth_role_id,
        delegate_user_id: payload.userId,
        start_date: payload.startDate,
        end_date: payload.endDate,
        reason: payload.reason,
      })
      success('Proxy coverage active', `Temporary ${activeTask.value.role_name} coverage granted.`)
    }
    closeAction()
    await refresh()
  } catch (err: unknown) {
    toastError('Action failed', err instanceof Error ? err.message : 'Could not complete coverage action.')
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

    <div v-if="error" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
      {{ error }}
    </div>

    <div v-else-if="!loadingStuck && !stuckTasks.length" class="rounded-xl border border-slate-200 bg-white p-8 text-center">
      <CheckCircle2 class="w-8 h-8 text-emerald-500 mx-auto mb-2" />
      <p class="text-sm font-semibold text-slate-800">No stuck approvals</p>
      <p class="text-xs text-slate-500 mt-1">All active approval steps currently have holders and no unresolved escalations.</p>
    </div>

    <div v-else class="rounded-xl border border-black/10 bg-white overflow-x-auto">
      <Table>
        <TableHeader>
          <TableRow class="hover:bg-transparent">
            <TableHead class="text-xs font-semibold text-black/50">Contract</TableHead>
            <TableHead class="text-xs font-semibold text-black/50">Waiting On</TableHead>
            <TableHead class="text-xs font-semibold text-black/50">Reason</TableHead>
            <TableHead class="text-xs font-semibold text-black/50">Elapsed</TableHead>
            <TableHead class="text-xs font-semibold text-black/50 text-right w-16">Actions</TableHead>
          </TableRow>
        </TableHeader>
        <TableBody>
          <template v-if="loadingStuck">
            <TableRow v-for="i in 4" :key="i">
              <TableCell><div class="h-4 w-40 animate-pulse rounded bg-slate-100" /><div class="mt-1.5 h-3 w-24 animate-pulse rounded bg-slate-100" /></TableCell>
              <TableCell><div class="h-4 w-28 animate-pulse rounded bg-slate-100" /></TableCell>
              <TableCell><div class="h-5 w-24 animate-pulse rounded-full bg-slate-100" /></TableCell>
              <TableCell><div class="h-4 w-12 animate-pulse rounded bg-slate-100" /></TableCell>
              <TableCell class="text-right"><div class="ml-auto h-8 w-8 animate-pulse rounded-lg bg-slate-100" /></TableCell>
            </TableRow>
          </template>
          <template v-else>
            <TableRow v-for="task in stuckTasks" :key="task.task_id">
              <TableCell class="min-w-[200px]">
                <p class="font-semibold text-sm text-slate-900">{{ task.bp_name }}</p>
                <p class="font-mono text-xs text-slate-400 mt-0.5">{{ task.contract_id }}</p>
              </TableCell>
              <TableCell class="min-w-[160px]">
                <p class="text-sm font-medium text-slate-800">{{ task.role_name }}</p>
                <p v-if="task.escalation_reason" class="text-xs text-red-600 mt-0.5 line-clamp-2">
                  {{ task.escalation_reason }}
                </p>
              </TableCell>
              <TableCell class="whitespace-nowrap">
                <span
                  class="inline-flex items-center gap-1 rounded-full border px-2.5 py-0.5 text-xs font-semibold"
                  :class="reasonBadge(task.stuck_reason).cls"
                >
                  <AlertTriangle class="w-3 h-3" />
                  {{ reasonBadge(task.stuck_reason).label }}
                </span>
              </TableCell>
              <TableCell class="whitespace-nowrap font-medium text-sm text-slate-700 tabular-nums">
                {{ task.waiting_hours }}h
              </TableCell>
              <TableCell class="text-right">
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
              </TableCell>
            </TableRow>
          </template>
        </TableBody>
      </Table>
    </div>

    <StuckApprovalActionDialogs
      :active-task="activeTask"
      :action-kind="actionKind"
      :users="users"
      :saving="saving"
      :restart-target="restartTarget"
      :restarting="restarting"
      @close-action="closeAction"
      @submit-action="handleSubmit"
      @close-restart="restartTarget = null"
      @confirm-restart="handleRestartContract"
    />
  </div>
</template>
