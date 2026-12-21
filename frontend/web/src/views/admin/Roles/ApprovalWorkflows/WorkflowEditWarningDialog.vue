<script setup lang="ts">
import { ref, watch } from 'vue'
import { AlertTriangle, FileText, KeyRound, Loader2, ShieldAlert } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useWorkflowBuilder } from '@/composables/useWorkflowBuilder'
import type { ContractTypeWithWorkflow } from '@/types/workflow'

const props = withDefaults(defineProps<{
  open: boolean
  contractType: ContractTypeWithWorkflow | null
  mode?: 'edit' | 'deactivate'
}>(), {
  mode: 'edit',
})

const emit = defineEmits<{
  'update:open': [val: boolean]
  verified: [editAuthToken: string]
  cancel: []
}>()

const { verifyWorkflowEditPassword } = useWorkflowBuilder()

const step = ref<'warning' | 'password'>('warning')
const password = ref('')
const verifying = ref(false)
const errorMsg = ref('')

watch(
  () => props.open,
  (isOpen) => {
    if (isOpen) {
      step.value = 'warning'
      password.value = ''
      errorMsg.value = ''
    }
  },
)

function closeDialog() {
  if (verifying.value) return
  emit('update:open', false)
  emit('cancel')
}

async function handleVerify() {
  if (!props.contractType || !password.value) return
  verifying.value = true
  errorMsg.value = ''
  try {
    const token = await verifyWorkflowEditPassword(props.contractType.contract_type_id, password.value)
    emit('verified', token)
    emit('update:open', false)
  } catch (err) {
    errorMsg.value = err instanceof Error ? err.message : 'Invalid password.'
  } finally {
    verifying.value = false
  }
}
</script>

<template>
  <Dialog :open="open" @update:open="val => { if (!val) closeDialog() }">
    <DialogContent class="max-w-md rounded-2xl p-6 gap-4">
      <template v-if="step === 'warning'">
        <DialogHeader class="text-center">
          <div class="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-amber-50 text-amber-600">
            <AlertTriangle class="h-6 w-6" />
          </div>
          <DialogTitle class="text-center text-lg font-bold text-slate-900">
            Existing Contracts Detected
          </DialogTitle>
          <DialogDescription class="mt-1 text-center font-montserrat text-xs text-slate-500 leading-relaxed">
            {{ mode === 'deactivate'
              ? 'Archiving and deactivating this workflow affects live contracts tied to '
              : 'You are about to edit the approval workflow for '
            }}
            <strong class="text-slate-900">{{ contractType?.contract_type_name }}</strong>.
          </DialogDescription>
        </DialogHeader>

        <div class="space-y-2 rounded-xl border border-amber-200 bg-amber-50/70 p-4 text-xs text-amber-900">
          <div class="flex items-center justify-between gap-2">
            <span class="flex items-center gap-2 font-medium">
              <FileText class="h-4 w-4 text-amber-600 shrink-0" />
              Total existing contracts
            </span>
            <span class="rounded-full bg-white px-2.5 py-0.5 font-bold tabular-nums text-slate-900 border border-amber-200">
              {{ contractType?.total_contracts_count ?? 0 }}
            </span>
          </div>

          <div class="flex items-center justify-between gap-2">
            <span class="flex items-center gap-2 font-medium">
              <ShieldAlert class="h-4 w-4 text-amber-600 shrink-0" />
              Ongoing contracts
            </span>
            <span class="rounded-full bg-amber-100 px-2.5 py-0.5 font-bold tabular-nums text-amber-900">
              {{ contractType?.in_progress_contracts_count ?? 0 }}
            </span>
          </div>

          <div v-if="contractType && !contractType.is_active" class="pt-2 border-t border-amber-200/70 flex items-center justify-between gap-2">
            <span class="font-medium">Contract Type Status</span>
            <span class="rounded-full border border-slate-300 bg-white px-2 py-0.5 text-[11px] font-semibold text-slate-700">
              Deactivated
            </span>
          </div>

          <p v-if="mode === 'deactivate'" class="pt-2 border-t border-amber-200/70 font-montserrat text-[11px] leading-relaxed text-amber-800">
            This contract type will be archived and removed from dropdowns. Existing ongoing contracts will fall back to default <strong>Manager</strong> approval.
          </p>
        </div>

        <p class="text-center text-xs text-slate-600">Do you want to proceed and verify your password?</p>

        <div class="flex justify-end gap-2 pt-2">
          <Button type="button" variant="outline" @click="closeDialog">Cancel</Button>
          <Button type="button" class="bg-brand-navy hover:bg-brand-dark text-white" @click="step = 'password'">
            Yes, Proceed
          </Button>
        </div>
      </template>

      <template v-else>
        <DialogHeader class="text-center">
          <div class="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-brand-navy/8 text-brand-navy">
            <KeyRound class="h-6 w-6" />
          </div>
          <DialogTitle class="text-center text-lg font-bold text-slate-900">Verify Your Password</DialogTitle>
          <DialogDescription class="mt-1 text-center font-montserrat text-xs text-slate-500">
            Re-enter your password to {{ mode === 'deactivate' ? 'archive and deactivate' : 'unlock editing for' }} {{ contractType?.contract_type_name }}.
          </DialogDescription>
        </DialogHeader>

        <form class="space-y-4 text-left" @submit.prevent="handleVerify">
          <div class="space-y-1.5">
            <label class="text-xs font-semibold text-slate-700" for="wf-edit-password">
              Current Password <span class="text-red-500">*</span>
            </label>
            <input
              id="wf-edit-password"
              v-model="password"
              type="password"
              required
              autocomplete="current-password"
              placeholder="Enter your password"
              class="h-10 w-full rounded-lg border border-slate-200 px-3 text-sm focus-visible:outline-2 focus-visible:outline-brand-blue"
            />
          </div>

          <p v-if="errorMsg" role="alert" class="rounded-lg border border-red-200 bg-red-50 p-2.5 text-xs text-red-700">
            {{ errorMsg }}
          </p>

          <div class="flex justify-end gap-2 pt-2">
            <Button type="button" variant="outline" :disabled="verifying" @click="closeDialog">Cancel</Button>
            <Button type="submit" :disabled="verifying || !password" class="bg-brand-navy hover:bg-brand-dark text-white">
              <Loader2 v-if="verifying" class="h-4 w-4 mr-1.5 animate-spin" />
              {{ mode === 'deactivate' ? 'Confirm & Deactivate' : 'Unlock Editor' }}
            </Button>
          </div>
        </form>
      </template>
    </DialogContent>
  </Dialog>
</template>
