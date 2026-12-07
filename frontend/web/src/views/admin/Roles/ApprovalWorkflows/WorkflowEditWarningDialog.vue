<script setup lang="ts">
import { ref, watch } from 'vue'
import { AlertTriangle, KeyRound, Loader2 } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useWorkflowBuilder } from '@/composables/useWorkflowBuilder'
import type { ContractTypeWithWorkflow } from '@/types/workflow'

const props = defineProps<{
  open: boolean
  contractType: ContractTypeWithWorkflow | null
}>()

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
    <DialogContent class="max-w-md rounded-2xl p-6">
      <template v-if="step === 'warning'">
        <DialogHeader class="text-center sm:text-left">
          <div class="mx-auto sm:mx-0 mb-3 flex h-12 w-12 items-center justify-center rounded-full bg-amber-50 text-amber-600">
            <AlertTriangle class="h-6 w-6" />
          </div>
          <DialogTitle class="text-lg font-bold text-slate-900">
            WARNING: Existing Contracts Detected
          </DialogTitle>
          <DialogDescription class="mt-1 font-montserrat text-sm text-slate-600 leading-relaxed">
            You are editing a workflow for
            <strong class="text-slate-900">{{ contractType?.contract_type_name }}</strong>,
            which has
            <strong class="text-slate-900">{{ contractType?.total_contracts_count ?? 0 }}</strong>
            existing contract(s)
            <span v-if="(contractType?.in_progress_contracts_count ?? 0) > 0">
              ({{ contractType?.in_progress_contracts_count }} currently in progress)
            </span>.
            Do you want to proceed?
          </DialogDescription>
        </DialogHeader>

        <div class="mt-4 flex justify-end gap-2">
          <Button type="button" variant="outline" @click="closeDialog">Cancel</Button>
          <Button type="button" class="bg-brand-navy hover:bg-brand-dark text-white" @click="step = 'password'">
            Yes, Proceed
          </Button>
        </div>
      </template>

      <template v-else>
        <DialogHeader>
          <div class="mb-3 flex h-11 w-11 items-center justify-center rounded-full bg-[#EEF2FF] text-brand-navy">
            <KeyRound class="h-5 w-5" />
          </div>
          <DialogTitle class="text-lg font-bold text-slate-900">Verify Your Password</DialogTitle>
          <DialogDescription class="font-montserrat text-xs text-slate-600">
            Re-enter your password to unlock editing for {{ contractType?.contract_type_name }}.
          </DialogDescription>
        </DialogHeader>

        <form class="mt-3 space-y-4" @submit.prevent="handleVerify">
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

          <div class="flex justify-end gap-2">
            <Button type="button" variant="outline" :disabled="verifying" @click="closeDialog">Cancel</Button>
            <Button type="submit" :disabled="verifying || !password" class="bg-brand-navy hover:bg-brand-dark text-white">
              <Loader2 v-if="verifying" class="h-4 w-4 mr-1.5 animate-spin" />
              Unlock Editor
            </Button>
          </div>
        </form>
      </template>
    </DialogContent>
  </Dialog>
</template>
