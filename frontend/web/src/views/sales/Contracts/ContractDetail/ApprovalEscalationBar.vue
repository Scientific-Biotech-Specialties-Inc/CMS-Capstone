<script setup lang="ts">
import { ref } from 'vue'
import { AlertTriangle, Loader2 } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useToast } from '@/composables/useToast'
import { useApprovalCoverage } from '@/composables/useApprovalCoverage'

const props = defineProps<{
  contractId: string
  tasks: { id: number; role_name: string; status: string; escalated_at: string | null }[]
}>()

const emit = defineEmits<{ escalated: [] }>()

const { success, error: toastError } = useToast()
const { escalateTask, saving } = useApprovalCoverage()

const selectedTask = ref<{ id: number; role_name: string } | null>(null)
const reason = ref('')

function openEscalate(task: { id: number; role_name: string }) {
  selectedTask.value = task
  reason.value = ''
}

async function submitEscalation() {
  if (!selectedTask.value) return
  if (reason.value.trim().length < 5) {
    toastError('Reason required', 'Enter at least 5 characters.')
    return
  }

  try {
    await escalateTask(props.contractId, selectedTask.value.id, reason.value.trim())
    selectedTask.value = null
    success('Escalated to Admin', 'Administrators have been notified to assign backup coverage.')
    emit('escalated')
  } catch (err: any) {
    toastError('Escalation failed', err?.message ?? 'Could not escalate task.')
  }
}
</script>

<template>
  <div v-if="tasks.length" class="rounded-xl border border-amber-200 bg-amber-50/70 px-4 py-3 flex flex-wrap items-center justify-between gap-3">
    <div class="flex items-center gap-2.5 text-xs text-amber-900">
      <AlertTriangle class="w-4 h-4 text-amber-600 shrink-0" />
      <span>
        {{ tasks.some(t => t.status === 'on_hold') ? 'No active reviewer is assigned for' : 'Still awaiting a decision after 48 hours for' }}
        <strong>{{ tasks.map(t => t.role_name).join(', ') }}</strong>? Escalate to Admin without editing the workflow.
      </span>
    </div>
    <div class="flex flex-wrap gap-2">
      <Button
        v-for="task in tasks"
        :key="task.id"
        variant="outline"
        size="sm"
        class="border-amber-300 bg-white text-amber-900 hover:bg-amber-100"
        :disabled="Boolean(task.escalated_at)"
        @click="openEscalate(task)"
      >
        {{ task.escalated_at ? `${task.role_name} Escalated` : `Escalate ${task.role_name}` }}
      </Button>
    </div>
  </div>

  <Dialog :open="selectedTask !== null" @update:open="val => { if (!val && !saving) selectedTask = null }">
    <DialogContent v-if="selectedTask" class="rounded-2xl p-6 max-w-md">
      <DialogHeader>
        <DialogTitle class="text-lg font-bold text-slate-800">Escalate Missing Reviewer</DialogTitle>
        <DialogDescription class="text-xs text-slate-500">
          Notify Admins to reassign or cover {{ selectedTask.role_name }} for this contract.
        </DialogDescription>
      </DialogHeader>
      <form class="space-y-4 mt-2" @submit.prevent="submitEscalation">
        <div class="space-y-1.5">
          <label class="text-xs font-semibold text-slate-700">Reason <span class="text-red-500">*</span></label>
          <textarea
            v-model="reason"
            rows="3"
            required
            minlength="5"
            maxlength="500"
            placeholder="e.g. Department Manager is on leave with no active delegate..."
            class="w-full rounded-lg border border-slate-200 p-2.5 text-sm"
          />
        </div>
        <div class="flex justify-end gap-2">
          <Button type="button" variant="outline" :disabled="saving" @click="selectedTask = null">Cancel</Button>
          <Button type="submit" :disabled="saving" class="bg-brand-navy hover:bg-brand-dark text-white">
            <Loader2 v-if="saving" class="w-4 h-4 mr-1.5 animate-spin" />
            Send Escalation
          </Button>
        </div>
      </form>
    </DialogContent>
  </Dialog>
</template>
