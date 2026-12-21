<script setup lang="ts">
import { computed } from 'vue'
import { workflowStatusBadge } from '@/types/contract'
import type { ContractApprovalStatus, ContractWorkflowStatus } from '@/types/contract'

const props = withDefaults(
  defineProps<{
    workflowStatus: ContractWorkflowStatus | null
    approvalStatus: ContractApprovalStatus
    hasPendingApprovalWorkflow?: boolean
    hasCategoryWorkflow?: boolean
    size?: 'sm' | 'md'
  }>(),
  { size: 'sm' }
)

const sizeClasses = computed(() =>
  props.size === 'md'
    ? 'px-3 py-1 text-xs font-semibold rounded-full border'
    : 'text-xs font-medium px-2.5 py-0.5 rounded-full border whitespace-nowrap w-fit'
)

const badge = computed(() => {
  if (props.workflowStatus) {
    return { label: props.workflowStatus, cls: workflowStatusBadge[props.workflowStatus] }
  }
  if (props.approvalStatus === 'Pending' && props.hasPendingApprovalWorkflow) {
    return { label: 'In Approval', cls: 'bg-brand-blue/10 text-brand-navy border-brand-blue/25' }
  }
  if (props.approvalStatus === 'Pending' && props.hasCategoryWorkflow === false) {
    return { label: 'No Workflow', cls: 'bg-amber-50 text-amber-700 border-amber-200/60' }
  }
  return null
})
</script>

<template>
  <span v-if="badge" :class="[sizeClasses, badge.cls]">
    {{ badge.label }}
  </span>
</template>
