<script setup lang="ts">
import { reactive, ref, computed } from 'vue'
import { Save, Loader2 } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { useToast } from '@/composables/useToast'
import { useWorkflowBuilder } from '@/composables/useWorkflowBuilder'
import type {
  AssignableRole,
  ContractTypeWithWorkflow,
  ExecutionReviewers,
  RestartScope,
  ResubmitMode,
  Workflow,
  WorkflowStep,
} from '@/types/workflow'
import InternalApprovalSteps from './InternalApprovalSteps.vue'
import ExecutionWorkflowSettings from './ExecutionWorkflowSettings.vue'
import ActivateWorkflowDialog from './ActivateWorkflowDialog.vue'
import WorkflowRemarkDialog from './WorkflowRemarkDialog.vue'
import WorkflowEditWarningDialog from './WorkflowEditWarningDialog.vue'

const props = defineProps<{
  contractType: ContractTypeWithWorkflow
  workflow: Workflow | null
  assignableRoles: AssignableRole[]
  editAuthToken?: string | null
}>()

const emit = defineEmits<{
  saved: [status: 'draft' | 'active', restartedCount: number]
}>()

const { error: toastError } = useToast()
const { saveWorkflow, lastSaveMeta, getStoredEditAuthToken } = useWorkflowBuilder()

const isEditing = computed(() => !!props.workflow)
const createsVersion = computed(() => props.workflow?.status === 'active' || props.workflow?.has_runs === true)
const activeVersion = computed(() => props.contractType.active_workflow?.id)
const activationLabel = computed(() => (activeVersion.value || createsVersion.value ? 'Activate New Version' : 'Activate'))
const requiresRemarkForDraft = computed(() => isEditing.value || (props.contractType.total_contracts_count ?? 0) > 0)

const showActivation = ref(false)
const showDraftRemark = ref(false)
const showPasswordPrompt = ref(false)
const pendingRetry = ref<{ status: 'draft' | 'active'; remark?: string; scope?: RestartScope; contractIds?: number[] } | null>(null)
const currentEditToken = ref<string | null>(
  props.editAuthToken ?? getStoredEditAuthToken?.(props.contractType.contract_type_id) ?? null,
)

const form = reactive({
  name: props.workflow?.name ?? `${props.contractType.contract_type_name} Approval`,
  resubmitMode: (props.workflow?.resubmit_mode ?? 'restart') as ResubmitMode,
})

const steps = ref<WorkflowStep[]>(
  props.workflow ? JSON.parse(JSON.stringify(props.workflow.steps)) : [],
)

const saving = ref(false)
const reviewers = ref<ExecutionReviewers>({ ...props.workflow?.execution_reviewers })
const saveError = ref<string | null>(null)

function onDraftClick() {
  if (requiresRemarkForDraft.value) {
    showDraftRemark.value = true
  } else {
    void doSave('draft')
  }
}

async function doSave(
  status: 'draft' | 'active',
  opts?: { edit_remark?: string; restart_scope?: RestartScope; restart_contract_ids?: number[] },
) {
  if (saving.value) return
  showActivation.value = false
  showDraftRemark.value = false
  saveError.value = null
  saving.value = true
  try {
    const savedId = createsVersion.value ? undefined : props.workflow?.id
    await saveWorkflow(
      {
        contract_type_id: props.contractType.contract_type_id,
        name: form.name,
        status,
        replace_active_workflow_id: status === 'active' && activeVersion.value !== savedId ? activeVersion.value : undefined,
        replace_draft_workflow_id: createsVersion.value && props.workflow?.status === 'draft' ? props.workflow.id : undefined,
        resubmit_mode: form.resubmitMode,
        edit_remark: opts?.edit_remark,
        edit_auth_token: currentEditToken.value ?? undefined,
        restart_scope: opts?.restart_scope,
        restart_contract_ids: opts?.restart_contract_ids,
        execution_reviewers: reviewers.value,
        steps: steps.value.map((s, i) => ({ ...s, order_index: i + 1 })),
      },
      savedId,
    )
    emit('saved', status, lastSaveMeta?.value?.restarted_count ?? 0)
  } catch (e: unknown) {
    const err = e as Error & { passwordRequired?: boolean }
    if (err?.passwordRequired) {
      pendingRetry.value = {
        status,
        remark: opts?.edit_remark,
        scope: opts?.restart_scope,
        contractIds: opts?.restart_contract_ids,
      }
      showPasswordPrompt.value = true
      return
    }
    saveError.value = err instanceof Error ? err.message : 'Failed to save workflow.'
    toastError('Could not save workflow', saveError.value ?? undefined)
  } finally {
    saving.value = false
  }
}

async function onPasswordVerified(token: string) {
  currentEditToken.value = token
  const retry = pendingRetry.value
  pendingRetry.value = null
  if (retry) {
    await doSave(retry.status, {
      edit_remark: retry.remark,
      restart_scope: retry.scope,
      restart_contract_ids: retry.contractIds,
    })
  }
}
</script>

<template>
  <div class="space-y-4">
    <header>
      <h1 class="text-xl font-bold text-slate-900 sm:text-2xl">
        {{ isEditing ? 'Edit Workflow' : 'Create Workflow' }} · {{ contractType.contract_type_name }}
      </h1>
      <p class="mt-2 font-montserrat text-sm text-slate-600">
        Set the approval order and choose who confirms each execution stage.
      </p>
      <p v-if="workflow?.edit_remark" class="mt-1 font-montserrat text-xs text-slate-500">
        Last audit remark: "{{ workflow.edit_remark }}"
      </p>
    </header>

    <fieldset :disabled="saving" class="min-w-0 space-y-4">
      <div class="grid gap-4 rounded-xl border border-slate-200 bg-white p-4 sm:grid-cols-2 sm:p-6">
        <label class="flex flex-col gap-2 text-sm font-semibold text-slate-800">
          Workflow Name
          <input v-model="form.name" type="text" maxlength="255"
            class="h-10 w-full rounded-lg border border-slate-200 px-4 text-sm font-normal focus-visible:outline-2 focus-visible:outline-brand-blue" />
        </label>
        <label class="flex flex-col gap-2 text-sm font-semibold text-slate-800">
          On Rejection
          <select v-model="form.resubmitMode"
            class="h-10 w-full rounded-lg border border-slate-200 bg-white px-4 text-sm font-normal focus-visible:outline-2 focus-visible:outline-brand-blue">
            <option value="restart">Restart from the beginning</option>
            <option value="resume_at_rejected">Resume at the rejected step</option>
          </select>
        </label>
      </div>

      <div class="grid items-start gap-4 xl:grid-cols-2">
        <InternalApprovalSteps v-model="steps" :roles="assignableRoles" />
        <ExecutionWorkflowSettings :reviewers="reviewers" :roles="assignableRoles" @change="reviewers = $event" />
      </div>
    </fieldset>

    <p v-if="saveError" role="alert" class="rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-700">
      {{ saveError }}
    </p>

    <div class="flex flex-wrap items-center justify-end gap-2 border-t border-slate-200 pt-4">
      <Button variant="outline" :disabled="saving" @click="onDraftClick">
        <Loader2 v-if="saving" class="size-4 animate-spin" />
        {{ createsVersion ? 'Save as New Draft' : 'Save Draft' }}
      </Button>
      <Button :disabled="saving" class="bg-brand-navy text-white hover:bg-brand-dark" @click="showActivation = true">
        <Loader2 v-if="saving" class="size-4 animate-spin" />
        <Save v-else class="size-4" />
        {{ activationLabel }}
      </Button>
    </div>
  </div>

  <ActivateWorkflowDialog
    v-model:open="showActivation"
    :contract-type-id="contractType.contract_type_id"
    :contract-type-name="contractType.contract_type_name"
    :action-label="activationLabel"
    :saving="saving"
    @confirm="(payload) => doSave('active', payload)"
  />

  <WorkflowRemarkDialog
    v-model:open="showDraftRemark"
    :title="createsVersion ? 'Save as New Draft' : 'Save Draft Changes'"
    description="Enter a remark describing the edits made to this workflow."
    confirm-label="Yes, Save Draft"
    :loading="saving"
    @confirm="(remark) => doSave('draft', { edit_remark: remark })"
  />

  <WorkflowEditWarningDialog
    v-model:open="showPasswordPrompt"
    :contract-type="contractType"
    @verified="onPasswordVerified"
  />
</template>
