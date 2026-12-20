<script setup lang="ts">
import { reactive, ref } from 'vue'
import { AlertCircle, CopyPlus, Loader2 } from 'lucide-vue-next'
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription, DialogFooter } from '@/components/ui/dialog'
import { Button } from '@/components/ui/button'
import FormField from '@/components/shared/FormField.vue'
import { required, minLength } from '@/lib/validation'
import { useFormValidation } from '@/composables/useFormValidation'
import { useToast } from '@/composables/useToast'
import { useWorkflowBuilder } from '@/composables/useWorkflowBuilder'

const props = defineProps<{
  open: boolean
  sourceWorkflowId: number
  sourceName: string
}>()

const emit = defineEmits<{
  close: []
  duplicated: [payload: { contractTypeId: number; workflowId: number; contractTypeName: string }]
}>()

const { error: toastError } = useToast()
const { duplicateWorkflow } = useWorkflowBuilder()

const form = reactive({
  newContractTypeName: '',
  name: `${props.sourceName} (Template)`,
})

const { errors, touched, validateField, validateAll } = useFormValidation(form, {
  newContractTypeName: [
    required('New contract type name is required.'),
    minLength(3, 'Contract type name must be at least 3 characters.'),
  ],
  name: [
    required('Workflow name is required.'),
    minLength(3, 'Workflow name must be at least 3 characters.'),
  ],
})

const saving = ref(false)
const saveError = ref<string | null>(null)

async function handleCreateFromTemplate() {
  if (!validateAll()) return
  saveError.value = null
  saving.value = true
  try {
    const created = await duplicateWorkflow(props.sourceWorkflowId, {
      newContractTypeName: form.newContractTypeName.trim(),
      name: form.name.trim(),
    })
    emit('duplicated', {
      contractTypeId: created.contract_type_id,
      workflowId: created.id,
      contractTypeName: form.newContractTypeName.trim(),
    })
  } catch (e: unknown) {
    saveError.value = e instanceof Error ? e.message : 'Failed to create workflow from template.'
    toastError('Could not create from template', saveError.value ?? undefined)
  } finally {
    saving.value = false
  }
}
</script>

<template>
  <Dialog :open="open" @update:open="(v: boolean) => !v && !saving && emit('close')">
    <DialogContent class="max-w-md rounded-2xl p-6 gap-4">
      <DialogHeader class="text-center">
        <div class="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-brand-blue/10 text-brand-blue">
          <CopyPlus class="h-6 w-6" />
        </div>
        <DialogTitle class="text-center text-lg font-bold text-slate-900">Use as Template</DialogTitle>
        <DialogDescription class="mt-1 text-center font-montserrat text-xs text-slate-500 leading-relaxed">
          Creates a brand-new contract type with a draft workflow copied from "{{ sourceName }}".
          The original workflow stays untouched.
        </DialogDescription>
      </DialogHeader>

      <form class="space-y-4 text-left" @submit.prevent="handleCreateFromTemplate">
        <FormField
          label="New Contract Type Name"
          :required="true"
          :error="touched.newContractTypeName ? errors.newContractTypeName : null"
        >
          <input
            v-model="form.newContractTypeName"
            @blur="validateField('newContractTypeName')"
            @input="validateField('newContractTypeName')"
            type="text"
            placeholder="e.g., Reagent Supply Lease"
            class="w-full h-10 rounded-lg border px-3 text-sm focus:outline-none focus:ring-2 transition"
            :class="touched.newContractTypeName && errors.newContractTypeName
              ? 'border-red-400 focus:border-red-400 focus:ring-red-400/15'
              : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15'"
          />
        </FormField>

        <FormField
          label="Draft Workflow Name"
          :required="true"
          :error="touched.name ? errors.name : null"
        >
          <input
            v-model="form.name"
            @blur="validateField('name')"
            @input="validateField('name')"
            type="text"
            class="w-full h-10 rounded-lg border px-3 text-sm focus:outline-none focus:ring-2 transition"
            :class="touched.name && errors.name
              ? 'border-red-400 focus:border-red-400 focus:ring-red-400/15'
              : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15'"
          />
        </FormField>

        <div
          v-if="saveError"
          role="alert"
          class="flex items-start gap-2.5 text-xs text-red-700 bg-red-50 border border-red-200 rounded-lg px-3 py-2.5"
        >
          <AlertCircle class="w-4 h-4 shrink-0 mt-0.5" />
          <span>{{ saveError }}</span>
        </div>

        <DialogFooter class="flex items-center justify-end gap-2 pt-2">
          <Button type="button" variant="outline" @click="emit('close')" :disabled="saving" class="h-9 px-4 text-sm">
            Cancel
          </Button>
          <Button type="submit" :disabled="saving" class="h-9 px-4 text-sm bg-brand-navy hover:bg-brand-dark text-white shadow-sm">
            <Loader2 v-if="saving" class="w-4 h-4 mr-1.5 animate-spin" />
            {{ saving ? 'Creating...' : 'Create & Open Draft' }}
          </Button>
        </DialogFooter>
      </form>
    </DialogContent>
  </Dialog>
</template>
