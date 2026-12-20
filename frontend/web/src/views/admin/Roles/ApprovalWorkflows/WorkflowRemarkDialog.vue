<script setup lang="ts">
import { ref, watch } from 'vue'
import { AlertTriangle, Loader2, PowerOff, Trash2 } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'

const props = withDefaults(defineProps<{
  open: boolean
  title: string
  description: string
  warningText?: string
  impactItems?: string[]
  confirmLabel?: string
  variant?: 'default' | 'destructive'
  icon?: 'warning' | 'trash' | 'power'
  loading?: boolean
  remarkLabel?: string
  remarkPlaceholder?: string
}>(), {
  confirmLabel: 'Confirm',
  variant: 'default',
  icon: 'warning',
  loading: false,
  remarkLabel: 'Reason / Audit Remark',
  remarkPlaceholder: 'Explain why this change is being made (min 5 characters)...',
})

const emit = defineEmits<{
  'update:open': [val: boolean]
  confirm: [remark: string]
  cancel: []
}>()

const remark = ref('')
const validationError = ref('')

watch(
  () => props.open,
  (isOpen) => {
    if (isOpen) {
      remark.value = ''
      validationError.value = ''
    }
  },
)

function closeDialog() {
  if (props.loading) return
  emit('update:open', false)
  emit('cancel')
}

function submit() {
  const trimmed = remark.value.trim()
  if (trimmed.length < 5) {
    validationError.value = 'Please enter at least 5 characters for audit purposes.'
    return
  }
  validationError.value = ''
  emit('confirm', trimmed)
}
</script>

<template>
  <Dialog :open="open" @update:open="val => { if (!val) closeDialog() }">
    <DialogContent class="max-w-md rounded-2xl p-6 gap-4">
      <DialogHeader class="text-center">
        <div
          class="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-2xl"
          :class="variant === 'destructive' ? 'bg-red-50 text-red-600' : 'bg-amber-50 text-amber-600'"
        >
          <Trash2 v-if="icon === 'trash'" class="h-6 w-6" />
          <PowerOff v-else-if="icon === 'power'" class="h-6 w-6" />
          <AlertTriangle v-else class="h-6 w-6" />
        </div>
        <DialogTitle class="text-center text-lg font-bold text-slate-900">{{ title }}</DialogTitle>
        <DialogDescription class="mt-1 text-center font-montserrat text-xs text-slate-500 leading-relaxed">
          {{ description }}
        </DialogDescription>
      </DialogHeader>

      <div
        v-if="warningText || (impactItems && impactItems.length)"
        class="space-y-2 rounded-xl border border-amber-200 bg-amber-50/80 p-4 text-xs text-amber-900"
      >
        <div v-if="warningText" class="flex items-start gap-2">
          <AlertTriangle class="h-4 w-4 shrink-0 mt-0.5 text-amber-600" />
          <span class="font-medium leading-relaxed">{{ warningText }}</span>
        </div>
        <ul v-if="impactItems && impactItems.length" class="space-y-1.5 pl-5 list-disc font-montserrat text-[11px] text-amber-800">
          <li v-for="(item, idx) in impactItems" :key="idx">{{ item }}</li>
        </ul>
      </div>

      <form class="space-y-4 text-left" @submit.prevent="submit">
        <div class="space-y-1.5">
          <label class="text-xs font-semibold text-slate-700">
            {{ remarkLabel }} <span class="text-red-500">*</span>
          </label>
          <textarea
            v-model="remark"
            rows="3"
            required
            minlength="5"
            maxlength="500"
            :placeholder="remarkPlaceholder"
            class="w-full rounded-lg border border-slate-200 p-3 text-sm focus-visible:outline-2 focus-visible:outline-brand-blue"
          />
          <p v-if="validationError" class="text-xs text-red-600">{{ validationError }}</p>
        </div>

        <p class="text-center text-xs font-medium text-slate-600">Are you sure you want to proceed?</p>

        <div class="flex justify-end gap-2 pt-2">
          <Button type="button" variant="outline" :disabled="loading" @click="closeDialog">Cancel</Button>
          <Button
            type="submit"
            :disabled="loading"
            :class="variant === 'destructive' ? 'bg-red-600 hover:bg-red-700 text-white' : 'bg-brand-navy hover:bg-brand-dark text-white'"
          >
            <Loader2 v-if="loading" class="h-4 w-4 mr-1.5 animate-spin" />
            {{ confirmLabel }}
          </Button>
        </div>
      </form>
    </DialogContent>
  </Dialog>
</template>
