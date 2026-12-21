import { ref } from 'vue'
import { shallowMount } from '@vue/test-utils'
import { afterEach, describe, expect, it, vi } from 'vitest'
import WorkflowEditor from './WorkflowEditor.vue'
import ActivateWorkflowDialog from './ActivateWorkflowDialog.vue'
import WorkflowRemarkDialog from './WorkflowRemarkDialog.vue'
import type { ContractTypeWithWorkflow, Workflow } from '@/types/workflow'

const { saveWorkflow, lastSaveMeta, getStoredEditAuthToken } = vi.hoisted(() => ({
  saveWorkflow: vi.fn().mockResolvedValue({}),
  lastSaveMeta: { value: { restarted_count: 1, restarted_contracts: [] } },
  getStoredEditAuthToken: vi.fn().mockReturnValue('edit-tok-1'),
}))
vi.mock('@/composables/useWorkflowBuilder', () => ({
  useWorkflowBuilder: () => ({
    saveWorkflow,
    lastSaveMeta: ref(lastSaveMeta.value),
    getStoredEditAuthToken,
  }),
}))
vi.mock('@/composables/useToast', () => ({ useToast: () => ({ error: vi.fn() }) }))

const contractType: ContractTypeWithWorkflow = {
  contract_type_id: 1,
  contract_type_name: 'Equipment Lease',
  is_active: true,
  total_contracts_count: 2,
  in_progress_contracts_count: 1,
  active_workflow: { id: 4, name: 'Active version', status: 'active', resubmit_mode: 'restart', step_count: 1, updated_at: null },
  draft_workflow: null,
}

function mountEditor(id: number, status: Workflow['status'], hasRuns = false) {
  return shallowMount(WorkflowEditor, {
    props: {
      contractType,
      assignableRoles: [],
      editAuthToken: 'edit-tok-1',
      workflow: { id, contract_type_id: 1, name: 'Edited version', status, has_runs: hasRuns, resubmit_mode: 'restart', steps: [] },
    },
    global: { renderStubDefaultSlot: true },
  })
}

describe('workflow version saves with remark and restart options', () => {
  afterEach(() => saveWorkflow.mockClear())

  it('creates a new version from the active workflow with remark and selected contract restarts', async () => {
    const editor = mountEditor(4, 'active', true)
    const button = editor.findAll('button-stub').find(button => button.text().includes('Activate New Version'))
    await button?.trigger('click')
    expect(saveWorkflow).not.toHaveBeenCalled()

    editor.getComponent(ActivateWorkflowDialog).vm.$emit('confirm', {
      edit_remark: 'Switched manager step to backup supervisor',
      restart_scope: 'selected_contracts',
      restart_contract_ids: [12, 15],
    })
    await Promise.resolve()

    expect(saveWorkflow).toHaveBeenCalledWith(
      expect.objectContaining({
        status: 'active',
        replace_active_workflow_id: 4,
        edit_remark: 'Switched manager step to backup supervisor',
        edit_auth_token: 'edit-tok-1',
        restart_scope: 'selected_contracts',
        restart_contract_ids: [12, 15],
      }),
      undefined,
    )
    editor.unmount()
  })

  it('activates the edited draft itself and requires remark on draft save', async () => {
    const editor = mountEditor(6, 'draft')

    const draftBtn = editor.findAll('button-stub').find(button => button.text().includes('Save Draft'))
    await draftBtn?.trigger('click')
    expect(saveWorkflow).not.toHaveBeenCalled()
    editor.getComponent(WorkflowRemarkDialog).vm.$emit('confirm', 'Refining draft step order')
    await Promise.resolve()
    expect(saveWorkflow).toHaveBeenCalledWith(
      expect.objectContaining({ status: 'draft', edit_remark: 'Refining draft step order' }),
      6,
    )

    saveWorkflow.mockClear()
    const activateBtn = editor.findAll('button-stub').find(button => button.text().includes('Activate New Version'))
    await activateBtn?.trigger('click')
    editor.getComponent(ActivateWorkflowDialog).vm.$emit('confirm', {
      edit_remark: 'Ready to go live',
      restart_scope: 'none',
      restart_contract_ids: [],
    })
    await Promise.resolve()
    expect(saveWorkflow).toHaveBeenCalledWith(
      expect.objectContaining({
        status: 'active',
        replace_active_workflow_id: 4,
        edit_remark: 'Ready to go live',
        restart_scope: 'none',
      }),
      6,
    )
    editor.unmount()
  })

  it('opens ActivateWorkflowDialog when activating an existing unused draft on a clean contract type', async () => {
    const cleanType: ContractTypeWithWorkflow = {
      contract_type_id: 9,
      contract_type_name: 'Clean Type',
      is_active: true,
      total_contracts_count: 0,
      in_progress_contracts_count: 0,
      active_workflow: null,
      draft_workflow: { id: 10, name: 'Unused Draft', status: 'draft', resubmit_mode: 'restart', step_count: 1, updated_at: null },
    }
    const editor = shallowMount(WorkflowEditor, {
      props: {
        contractType: cleanType,
        assignableRoles: [],
        workflow: { id: 10, contract_type_id: 9, name: 'Unused Draft', status: 'draft', has_runs: false, resubmit_mode: 'restart', steps: [] },
      },
      global: { renderStubDefaultSlot: true },
    })

    const activateBtn = editor.findAll('button-stub').find(button => button.text().includes('Activate'))
    await activateBtn?.trigger('click')
    expect(saveWorkflow).not.toHaveBeenCalled()
    expect(editor.getComponent(ActivateWorkflowDialog).props('open')).toBe(true)

    editor.getComponent(ActivateWorkflowDialog).vm.$emit('confirm', {
      edit_remark: 'Initial activation after review',
      restart_scope: 'none',
      restart_contract_ids: [],
    })
    await Promise.resolve()
    expect(saveWorkflow).toHaveBeenCalledWith(
      expect.objectContaining({
        status: 'active',
        edit_remark: 'Initial activation after review',
      }),
      10,
    )
    editor.unmount()
  })
})
