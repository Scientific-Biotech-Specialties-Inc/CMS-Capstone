<script setup lang="ts">
import { reactive, watch } from 'vue'
import { Loader2, ShieldCheck, UserCheck, Users } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import WorkflowRemarkDialog from './WorkflowRemarkDialog.vue'
import type { CoverageUser, StuckApprovalTask } from '@/types/workflow'

export type StuckActionKind = 'reassign' | 'override' | 'proxy'

const props = defineProps<{
  activeTask: StuckApprovalTask | null
  actionKind: StuckActionKind | null
  users: CoverageUser[]
  saving: boolean
  restartTarget: StuckApprovalTask | null
  restarting: boolean
}>()

const emit = defineEmits<{
  closeAction: []
  submitAction: [payload: { userId?: number; decision: 'approved' | 'rejected'; reason: string; startDate: string; endDate: string }]
  closeRestart: []
  confirmRestart: [reason: string]
}>()

const form = reactive({
  userId: '' as number | '',
  decision: 'approved' as 'approved' | 'rejected',
  reason: '',
  startDate: new Date().toISOString().slice(0, 10),
  endDate: new Date(Date.now() + 7 * 86400000).toISOString().slice(0, 10),
})

watch(() => props.activeTask, (task) => {
  if (!task) return
  form.userId = ''
  form.decision = 'approved'
  form.reason = ''
})

function handleSubmit() {
  emit('submitAction', {
    userId: form.userId ? Number(form.userId) : undefined,
    decision: form.decision,
    reason: form.reason.trim(),
    startDate: form.startDate,
    endDate: form.endDate,
  })
}
</script>

<template>
  <Dialog :open="activeTask !== null" @update:open="val => { if (!val && !saving) emit('closeAction') }">
    <DialogContent v-if="activeTask" class="rounded-2xl p-6 max-w-md gap-4">
      <DialogHeader class="text-center">
        <div class="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-brand-navy/8 text-brand-navy">
          <UserCheck v-if="actionKind === 'reassign'" class="h-6 w-6" />
          <Users v-else-if="actionKind === 'proxy'" class="h-6 w-6" />
          <ShieldCheck v-else class="h-6 w-6" />
        </div>
        <DialogTitle class="text-center text-lg font-bold text-slate-900">
          {{ actionKind === 'reassign' ? 'Reassign Approval Task' : actionKind === 'proxy' ? 'Assign Proxy Role Coverage' : 'Admin Approval Override' }}
        </DialogTitle>
        <DialogDescription class="mt-1 text-center font-montserrat text-xs text-slate-500">
          {{ activeTask.bp_name }} ({{ activeTask.role_name }})
        </DialogDescription>
      </DialogHeader>

      <form class="space-y-4 text-left" @submit.prevent="handleSubmit">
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
            class="w-full rounded-lg border border-slate-200 p-3 text-sm focus-visible:outline-2 focus-visible:outline-brand-blue" />
        </div>

        <div class="flex justify-end gap-2 pt-2">
          <Button type="button" variant="outline" :disabled="saving" @click="emit('closeAction')">Cancel</Button>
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
    @update:open="val => { if (!val && !restarting) emit('closeRestart') }"
    @confirm="(reason) => emit('confirmRestart', reason)"
  />
</template>
