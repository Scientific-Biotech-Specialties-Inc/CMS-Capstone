<script setup lang="ts">
import { ArrowDownWideNarrow, ArrowUpNarrowWide } from 'lucide-vue-next'
import type { SortDirection } from '@/utils/contractSort'

const props = withDefaults(defineProps<{
  modelValue: SortDirection
  descLabel?: string
  ascLabel?: string
}>(), {
  descLabel: 'Newest',
  ascLabel: 'Oldest',
})

const emit = defineEmits<{
  'update:modelValue': [value: SortDirection]
}>()

function setDirection(dir: SortDirection) {
  if (props.modelValue !== dir) {
    emit('update:modelValue', dir)
  }
}
</script>

<template>
  <div
    class="inline-flex items-center gap-0.5 bg-black/4 rounded-lg p-1 border border-black/8 shrink-0"
    role="group"
    aria-label="Sort order"
  >
    <button
      type="button"
      data-testid="sort-desc-btn"
      @click="setDirection('desc')"
      class="inline-flex items-center gap-1.5 px-2.5 py-1 text-xs rounded-md transition-all font-medium cursor-pointer"
      :class="modelValue === 'desc'
        ? 'bg-brand-navy text-white shadow-xs'
        : 'text-black/50 hover:text-black'"
      title="Sort newly created first (Descending)"
    >
      <ArrowDownWideNarrow class="w-3.5 h-3.5" />
      <span>{{ descLabel }} (Desc)</span>
    </button>
    <button
      type="button"
      data-testid="sort-asc-btn"
      @click="setDirection('asc')"
      class="inline-flex items-center gap-1.5 px-2.5 py-1 text-xs rounded-md transition-all font-medium cursor-pointer"
      :class="modelValue === 'asc'
        ? 'bg-brand-navy text-white shadow-xs'
        : 'text-black/50 hover:text-black'"
      title="Sort oldest first (Ascending)"
    >
      <ArrowUpNarrowWide class="w-3.5 h-3.5" />
      <span>{{ ascLabel }} (Asc)</span>
    </button>
  </div>
</template>
