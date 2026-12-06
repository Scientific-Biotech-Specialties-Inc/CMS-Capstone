<script setup lang="ts">
import { Plus, Pencil, Copy, Ellipsis, PowerOff, Trash2 } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { DropdownMenu, DropdownMenuContent, DropdownMenuItem, DropdownMenuTrigger } from '@/components/ui/dropdown-menu'
import type { ContractTypeWithWorkflow } from '@/types/workflow'

defineProps<{
  contractType: ContractTypeWithWorkflow
}>()

const emit = defineEmits<{
  create: []
  edit: [workflowId: number]
  duplicate: [workflowId: number, name: string]
  deactivate: [workflowId: number]
  deleteType: []
}>()
</script>

<template>
  <li class="grid gap-4 p-4 sm:grid-cols-2 sm:items-center lg:grid-cols-[minmax(0,1fr)_minmax(0,1.5fr)_14rem]">
    <div class="min-w-0">
      <p class="break-words text-sm font-semibold text-slate-900">{{ contractType.contract_type_name }}</p>
      <p v-if="!contractType.is_active" class="text-xs text-slate-600">Inactive Contract Type</p>
      <p v-else-if="(contractType.total_contracts_count ?? 0) > 0" class="font-montserrat text-xs text-slate-500">
        {{ contractType.total_contracts_count }} contract(s)
        <span v-if="(contractType.in_progress_contracts_count ?? 0) > 0">
          · {{ contractType.in_progress_contracts_count }} in progress
        </span>
      </p>
    </div>

    <div v-if="contractType.active_workflow" class="min-w-0">
      <p class="break-words text-sm font-medium text-slate-900">{{ contractType.active_workflow.name }}</p>
      <p class="font-montserrat text-xs text-slate-600">
        {{ contractType.active_workflow.step_count }} internal approval {{ contractType.active_workflow.step_count === 1 ? 'step' : 'steps' }} · Option 1B
      </p>
      <p v-if="contractType.active_workflow.edit_remark" class="mt-0.5 truncate font-montserrat text-[11px] text-slate-400" :title="contractType.active_workflow.edit_remark">
        Remark: {{ contractType.active_workflow.edit_remark }}
      </p>
    </div>
    <p v-else class="font-montserrat text-sm text-slate-600">Uses Manager Approval</p>

    <div class="flex flex-wrap items-center gap-2 sm:col-span-2 lg:col-span-1 lg:justify-end">
      <template v-if="contractType.active_workflow">
        <span class="rounded-full border border-emerald-200 bg-emerald-50 px-2 py-1 text-xs font-semibold text-emerald-700">Active</span>
        <Button v-if="!contractType.draft_workflow" variant="outline" size="sm" @click="emit('edit', contractType.active_workflow.id)">
          <Pencil class="size-4" /> Edit
        </Button>
      </template>
      <template v-else-if="!contractType.draft_workflow">
        <span class="rounded-full border border-amber-200/60 bg-amber-50 px-2.5 py-1 text-xs font-semibold text-amber-700">No Workflow</span>
        <Button variant="outline" size="sm" @click="emit('create')">
          <Plus class="size-4" /> Create Workflow
        </Button>
      </template>

      <DropdownMenu>
        <DropdownMenuTrigger as-child>
          <Button variant="ghost" size="icon" :aria-label="'Actions for ' + contractType.contract_type_name">
            <Ellipsis class="size-4" />
          </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end">
          <template v-if="contractType.active_workflow">
            <DropdownMenuItem @select="emit('duplicate', contractType.active_workflow!.id, contractType.active_workflow!.name)">
              <Copy class="size-4" /> Duplicate Workflow
            </DropdownMenuItem>
            <DropdownMenuItem class="text-amber-700" @select="emit('deactivate', contractType.active_workflow!.id)">
              <PowerOff class="size-4" /> Deactivate Workflow
            </DropdownMenuItem>
          </template>
          <DropdownMenuItem class="text-red-700" @select="emit('deleteType')">
            <Trash2 class="size-4" /> Delete Contract Type
          </DropdownMenuItem>
        </DropdownMenuContent>
      </DropdownMenu>
    </div>
  </li>
</template>
