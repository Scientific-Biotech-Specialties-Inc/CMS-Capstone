<script setup lang="ts">
import { ref, watch } from 'vue'
import { Loader2, Mail } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'

const props = defineProps<{
  open: boolean
  nudgeLabel: string
  targetRoles: string[]
  sending?: boolean
}>()

const emit = defineEmits<{
  'update:open': [val: boolean]
  confirm: [remark: string]
}>()

const remark = ref('')

watch(
  () => props.open,
  (isOpen) => {
    if (isOpen) remark.value = ''
  },
)

function submit() {
  emit('confirm', remark.value.trim())
}
</script>

<template>
  <Dialog :open="open" @update:open="val => { if (!val && !sending) emit('update:open', false) }">
    <DialogContent class="max-w-md rounded-2xl p-6">
      <DialogHeader class="text-center">
        <div class="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-[#EEF2FF] text-brand-navy">
          <Mail class="h-6 w-6" />
        </div>
        <DialogTitle class="text-center text-lg font-bold text-slate-900">{{ nudgeLabel }}</DialogTitle>
        <DialogDescription class="text-center font-montserrat text-xs text-slate-600 leading-relaxed">
          Send a reminder notification and email to
          <strong class="text-slate-800">{{ targetRoles.length ? targetRoles.join(', ') : 'Manager' }}</strong>.
          You may include a short note below.
        </DialogDescription>
      </DialogHeader>

      <form class="mt-3 space-y-4" @submit.prevent="submit">
        <div class="space-y-1.5">
          <div class="flex items-center justify-between">
            <label class="text-xs font-semibold text-slate-700" for="nudge-remark">
              Remark / Short Note <span class="font-normal text-slate-400">(optional)</span>
            </label>
            <span class="text-[11px] text-slate-400">{{ remark.length }}/500</span>
          </div>
          <textarea
            id="nudge-remark"
            v-model="remark"
            rows="3"
            maxlength="500"
            placeholder="Add context for the reviewer (e.g., Client is waiting for confirmation by Friday)..."
            class="w-full rounded-lg border border-slate-200 p-2.5 text-sm focus-visible:outline-2 focus-visible:outline-brand-blue"
          />
        </div>

        <div class="flex justify-end gap-2">
          <Button type="button" variant="outline" :disabled="sending" @click="emit('update:open', false)">Cancel</Button>
          <Button type="submit" :disabled="sending" class="bg-brand-navy hover:bg-brand-dark text-white">
            <Loader2 v-if="sending" class="h-4 w-4 mr-1.5 animate-spin" />
            Send Reminder
          </Button>
        </div>
      </form>
    </DialogContent>
  </Dialog>
</template>
