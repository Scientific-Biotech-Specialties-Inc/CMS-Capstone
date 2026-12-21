<script setup lang="ts">
import { reactive, ref, watch } from 'vue'
import { KeyRound, Loader2 } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import type { PlaybookClause, PlaybookClauseSavePayload } from '@/types/playbook'

const props = defineProps<{
  open: boolean
  clause: PlaybookClause | null
  saving?: boolean
}>()

const emit = defineEmits<{
  'update:open': [val: boolean]
  save: [payload: PlaybookClauseSavePayload]
}>()

const step = ref<'edit' | 'password'>('edit')
const formError = ref('')

const form = reactive({
  clause_code: '',
  category: '',
  title: '',
  standard_text: '',
  is_active: true,
  remark: '',
  password: '',
})

watch(
  () => [props.open, props.clause] as const,
  ([isOpen, clause]) => {
    if (!isOpen) return
    step.value = 'edit'
    formError.value = ''
    form.clause_code = clause?.clause_code ?? ''
    form.category = clause?.category ?? ''
    form.title = clause?.title ?? ''
    form.standard_text = clause?.standard_text ?? ''
    form.is_active = clause?.is_active ?? true
    form.remark = ''
    form.password = ''
  },
  { immediate: true },
)

function goToPasswordStep() {
  formError.value = ''
  if (!props.clause && !form.clause_code.trim()) {
    formError.value = 'Clause code is required.'
    return
  }
  if (!form.category.trim() || !form.title.trim()) {
    formError.value = 'Category and title are required.'
    return
  }
  if (form.standard_text.trim().length < 10) {
    formError.value = 'Standard clause text must be at least 10 characters.'
    return
  }
  if (form.remark.trim().length < 5) {
    formError.value = 'Audit remark is required (minimum 5 characters).'
    return
  }
  step.value = 'password'
}

function submitSave() {
  formError.value = ''
  if (!form.password) {
    formError.value = 'Enter your password to confirm this change.'
    return
  }
  emit('save', {
    clause_code: props.clause ? undefined : form.clause_code.trim().toUpperCase(),
    category: form.category.trim(),
    title: form.title.trim(),
    standard_text: form.standard_text.trim(),
    is_active: form.is_active,
    remark: form.remark.trim(),
    password: form.password,
  })
}
</script>

<template>
  <Dialog :open="open" @update:open="val => { if (!val && !saving) emit('update:open', false) }">
    <DialogContent class="max-w-xl rounded-2xl p-6 max-h-[90vh] overflow-y-auto">
      <template v-if="step === 'edit'">
        <DialogHeader>
          <DialogTitle class="text-lg font-bold text-slate-900">
            {{ clause ? `Edit Playbook Clause · ${clause.clause_code}` : 'Add AI Playbook Clause' }}
          </DialogTitle>
          <DialogDescription class="font-montserrat text-xs text-slate-600">
            Changes update the standard clause used during AI risk scans and are permanently recorded in the Audit Log.
          </DialogDescription>
        </DialogHeader>

        <form class="mt-3 space-y-4" @submit.prevent="goToPasswordStep">
          <div class="grid gap-3 sm:grid-cols-2">
            <div class="space-y-1.5">
              <label class="text-xs font-semibold text-slate-700" for="pb-code">Clause Code</label>
              <input
                id="pb-code"
                v-model="form.clause_code"
                type="text"
                maxlength="30"
                :disabled="!!clause"
                required
                placeholder="e.g. PAY-02"
                class="h-10 w-full rounded-lg border border-slate-200 px-3 text-sm uppercase disabled:bg-slate-100 disabled:text-slate-500"
              />
            </div>
            <div class="space-y-1.5">
              <label class="text-xs font-semibold text-slate-700" for="pb-category">Category</label>
              <input
                id="pb-category"
                v-model="form.category"
                type="text"
                maxlength="100"
                required
                placeholder="e.g. Payment Terms"
                class="h-10 w-full rounded-lg border border-slate-200 px-3 text-sm"
              />
            </div>
          </div>

          <div class="space-y-1.5">
            <label class="text-xs font-semibold text-slate-700" for="pb-title">Clause Title</label>
            <input
              id="pb-title"
              v-model="form.title"
              type="text"
              maxlength="150"
              required
              placeholder="Standard Payment Terms"
              class="h-10 w-full rounded-lg border border-slate-200 px-3 text-sm"
            />
          </div>

          <div class="space-y-1.5">
            <label class="text-xs font-semibold text-slate-700" for="pb-text">Standard Clause Text</label>
            <textarea
              id="pb-text"
              v-model="form.standard_text"
              rows="5"
              required
              minlength="10"
              maxlength="5000"
              class="w-full rounded-lg border border-slate-200 p-2.5 text-sm"
            />
          </div>

          <label class="flex items-center gap-2 text-xs font-semibold text-slate-700 cursor-pointer">
            <input v-model="form.is_active" type="checkbox" class="rounded border-slate-300" />
            Active clause (included in AI Risk Assessment scans)
          </label>

          <div class="space-y-1.5">
            <label class="text-xs font-semibold text-slate-700" for="pb-remark">
              Audit Remark <span class="text-red-500">*</span>
            </label>
            <textarea
              id="pb-remark"
              v-model="form.remark"
              rows="2"
              required
              minlength="5"
              maxlength="500"
              placeholder="Explain why this playbook clause is being changed..."
              class="w-full rounded-lg border border-slate-200 p-2.5 text-sm"
            />
          </div>

          <p v-if="formError" role="alert" class="text-xs text-red-600">{{ formError }}</p>

          <div class="flex justify-end gap-2">
            <Button type="button" variant="outline" @click="emit('update:open', false)">Cancel</Button>
            <Button type="submit" class="bg-brand-navy hover:bg-brand-dark text-white">Continue</Button>
          </div>
        </form>
      </template>

      <template v-else>
        <DialogHeader class="text-center">
          <div class="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-[#EEF2FF] text-brand-navy">
            <KeyRound class="h-6 w-6" />
          </div>
          <DialogTitle class="text-center text-lg font-bold text-slate-900">Confirm With Your Password</DialogTitle>
          <DialogDescription class="text-center font-montserrat text-xs text-slate-600">
            Verify your password to save <strong>{{ form.clause_code }}</strong> and record your remark in the Audit Log.
          </DialogDescription>
        </DialogHeader>

        <div class="mt-3 rounded-xl border border-slate-200 bg-slate-50 p-3 text-xs text-slate-700">
          <strong>Remark:</strong> "{{ form.remark.trim() }}"
        </div>

        <form class="mt-3 space-y-4" @submit.prevent="submitSave">
          <div class="space-y-1.5">
            <label class="text-xs font-semibold text-slate-700" for="pb-password">
              Current Password <span class="text-red-500">*</span>
            </label>
            <input
              id="pb-password"
              v-model="form.password"
              type="password"
              required
              autocomplete="current-password"
              placeholder="Enter your password"
              class="h-10 w-full rounded-lg border border-slate-200 px-3 text-sm"
            />
          </div>

          <p v-if="formError" role="alert" class="text-xs text-red-600">{{ formError }}</p>

          <div class="flex justify-end gap-2">
            <Button type="button" variant="outline" :disabled="saving" @click="step = 'edit'">Go Back</Button>
            <Button type="submit" :disabled="saving" class="bg-brand-navy hover:bg-brand-dark text-white">
              <Loader2 v-if="saving" class="h-4 w-4 mr-1.5 animate-spin" />
              Confirm &amp; Save Clause
            </Button>
          </div>
        </form>
      </template>
    </DialogContent>
  </Dialog>
</template>
