<script setup lang="ts">
import { ref, watch } from 'vue'
import { AlertCircle, Loader2, XCircle } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'

const props = defineProps<{
  open: boolean
  stageLabel: string
  loading: boolean
}>()

const emit = defineEmits<{
  'update:open': [value: boolean]
  confirm: [reason: string]
}>()

const reason = ref('')
const step = ref<'reason' | 'confirm'>('reason')
const error = ref('')

watch(() => props.open, (isOpen) => {
  if (isOpen) {
    reason.value = ''
    step.value = 'reason'
    error.value = ''
  }
})

function handleProceed() {
  if (!reason.value.trim()) {
    error.value = 'Please provide a reason for returning this submission.'
    return
  }
  error.value = ''
  step.value = 'confirm'
}

function handleFinalConfirm() {
  if (props.loading || !reason.value.trim()) return
  emit('confirm', reason.value.trim())
}
</script>

<template>
  <Dialog :open="open" @update:open="val => { if (!loading) $emit('update:open', val) }">
    <DialogContent class="max-w-md rounded-2xl p-6 font-poppins">
      <DialogHeader class="items-center text-center space-y-2">
        <div class="mx-auto mb-2 inline-flex size-12 items-center justify-center rounded-2xl bg-red-50 text-red-600">
          <XCircle class="size-6" />
        </div>
        <DialogTitle class="text-center text-lg font-bold text-slate-900">
          {{ step === 'reason' ? 'Return Submission' : 'Are you sure?' }}
        </DialogTitle>
        <DialogDescription class="text-xs font-montserrat text-slate-500">
          <template v-if="step === 'reason'">
            Explain what needs to be fixed so the contract owner can resubmit the {{ stageLabel }} document.
          </template>
          <template v-else>
            Are you sure you want to return this {{ stageLabel }} submission? The contract will stay at its current stage until resubmitted.
          </template>
        </DialogDescription>
      </DialogHeader>

      <div v-if="step === 'reason'" class="space-y-4 mt-2">
        <div class="space-y-1.5">
          <label class="text-xs font-semibold text-slate-700">
            Return Reason <span class="text-red-500">*</span>
          </label>
          <textarea
            v-model="reason"
            rows="3"
            maxlength="1000"
            :disabled="loading"
            placeholder="e.g. Signature is missing on page 4 or scan is illegible..."
            class="w-full rounded-lg border px-3 py-2 text-sm focus:outline-none focus:ring-2 transition"
            :class="error ? 'border-red-400 focus:ring-red-200' : 'border-slate-200 focus:border-brand-blue focus:ring-brand-blue/15'"
          />
          <p v-if="error" class="text-xs text-red-600 flex items-center gap-1">
            <AlertCircle class="size-3.5" /> {{ error }}
          </p>
        </div>

        <div class="flex items-center justify-end gap-2 pt-2">
          <Button type="button" variant="outline" size="sm" :disabled="loading" @click="$emit('update:open', false)">
            Cancel
          </Button>
          <Button type="button" size="sm" class="bg-red-600 hover:bg-red-700 text-white font-semibold" @click="handleProceed">
            Continue
          </Button>
        </div>
      </div>

      <div v-else class="space-y-4 mt-2">
        <div class="rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700 font-montserrat whitespace-pre-wrap break-words">
          <span class="block text-[10px] font-poppins font-semibold uppercase tracking-wider text-slate-400 mb-1">Return Reason</span>
          {{ reason.trim() }}
        </div>

        <div class="flex items-center justify-end gap-2 pt-2">
          <Button type="button" variant="outline" size="sm" :disabled="loading" @click="step = 'reason'">
            Back
          </Button>
          <Button
            type="button"
            size="sm"
            data-testid="final-return-submission-btn"
            :disabled="loading"
            class="bg-red-600 hover:bg-red-700 text-white font-semibold"
            @click="handleFinalConfirm"
          >
            <Loader2 v-if="loading" class="size-4 animate-spin" />
            Yes, Return Submission
          </Button>
        </div>
      </div>
    </DialogContent>
  </Dialog>
</template>
