<script setup lang="ts">
import { Lock, Plus, Trash2, X } from 'lucide-vue-next'
import type { EquipmentItem, EquipmentItemLockableField } from '@/types/contract'
import PrefixedNumberInput from './PrefixedNumberInput.vue'
import { createEmptyEquipmentRow, isEquipmentFieldLocked } from '@/composables/usePrsContractHandoff'

export interface EquipmentItemError {
  itemCode?: string
  description?: string
  serialNo?: string
  sbuNumber?: string
  brand?: string
  model?: string
}

const props = withDefaults(defineProps<{
  modelValue: EquipmentItem[]
  errors?: EquipmentItemError[]
  required?: boolean
  size?: 'sm' | 'md'
  maxItems?: number
  showItemDetails?: boolean
}>(), {
  errors: () => [],
  required: true,
  size: 'sm',
  maxItems: 20,
  showItemDetails: true,
})

const emit = defineEmits<{
  'update:modelValue': [items: EquipmentItem[]]
  'blur-field': [index: number, field: keyof EquipmentItem]
  'add-row': []
  'remove-row': [index: number]
  'clear-prs': [index: number]
}>()

const inputHeightCls = props.size === 'md' ? 'h-10 px-3.5' : 'h-9 px-3'
const lockedInputCls = 'disabled:bg-black/[0.04] disabled:text-black/60 disabled:cursor-not-allowed disabled:focus:ring-0'

function isLocked(item: EquipmentItem, field: EquipmentItemLockableField): boolean {
  return isEquipmentFieldLocked(item, field)
}

function updateField(index: number, field: keyof EquipmentItem, value: string) {
  const item = props.modelValue[index]
  if (!item) return
  if (field !== 'fromPrs' && field !== 'lockedFields' && field !== 'productId' && isLocked(item, field)) {
    return
  }
  const next = props.modelValue.map((row, idx) =>
    idx === index ? { ...row, [field]: value } : row
  )
  emit('update:modelValue', next)
}

function addRow() {
  if (props.modelValue.length >= props.maxItems) return
  emit('update:modelValue', [
    ...props.modelValue,
    createEmptyEquipmentRow(),
  ])
  emit('add-row')
}

function removeRow(index: number) {
  if (props.modelValue.length <= 1) return
  emit(
    'update:modelValue',
    props.modelValue.filter((_, idx) => idx !== index)
  )
  emit('remove-row', index)
}

function clearPrsRow(index: number) {
  const next = props.modelValue.map((row, idx) =>
    idx === index ? createEmptyEquipmentRow() : row
  )
  emit('update:modelValue', next)
  emit('clear-prs', index)
}
</script>

<template>
  <div class="md:col-span-4 space-y-4">
    <div
      v-for="(item, index) in modelValue"
      :key="index"
      class="rounded-xl border border-black/[0.08] bg-[#F8F9FA]/60 p-4 space-y-4"
    >
      <!-- Row Header -->
      <div class="flex flex-wrap items-center justify-between gap-2 pb-2 border-b border-black/[0.05]">
        <div class="flex items-center gap-2">
          <span class="text-xs font-semibold text-[#252578]">Item {{ index + 1 }}</span>
          <span
            v-if="item.fromPrs || item.productId"
            class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-[11px] font-medium bg-[#2E85D8]/10 text-[#252578] border border-[#2E85D8]/25"
            title="Fields provided by the synced PRS product catalog are locked. Empty fields remain editable."
          >
            <Lock class="w-3 h-3" />
            Synced from PRS
          </span>
        </div>

        <div class="flex items-center gap-2">
          <button
            v-if="item.fromPrs || item.productId"
            type="button"
            :title="`Clear synced PRS product from item ${index + 1}`"
            class="inline-flex items-center gap-1 h-7 px-2.5 rounded-lg border border-black/12 bg-white text-xs font-medium text-black/60 hover:text-black hover:bg-black/4 transition cursor-pointer"
            @click="clearPrsRow(index)"
          >
            <X class="w-3.5 h-3.5" />
            Clear PRS
          </button>

          <button
            v-if="modelValue.length > 1"
            type="button"
            :title="`Remove equipment row ${index + 1}`"
            :aria-label="`Remove equipment row ${index + 1}`"
            class="inline-flex items-center gap-1 h-7 px-2.5 rounded-lg border border-black/12 bg-white text-xs font-medium text-black/50 hover:text-[#EF4444] hover:border-red-300 hover:bg-red-50 transition cursor-pointer"
            @click="removeRow(index)"
          >
            <Trash2 class="w-3.5 h-3.5" />
            Remove
          </button>
        </div>
      </div>

      <!-- Item Code / Description / Serial No / SBU Number -->
      <div v-if="showItemDetails" class="grid grid-cols-1 md:grid-cols-4 gap-4 items-start">
        <!-- Item Code -->
        <div class="flex flex-col gap-1.5">
          <label class="text-xs font-semibold text-black/55">
            Item Code <span v-if="required" class="text-red-500">*</span>
          </label>
          <PrefixedNumberInput
            :model-value="item.itemCode ?? ''"
            prefix="ITM-"
            placeholder="0041"
            numeric-only
            :max-length="4"
            :disabled="isLocked(item, 'itemCode')"
            :error="!!errors[index]?.itemCode"
            @update:model-value="updateField(index, 'itemCode', $event)"
            @blur="emit('blur-field', index, 'itemCode')"
          />
          <p v-if="errors[index]?.itemCode" class="text-xs text-red-500">{{ errors[index]?.itemCode }}</p>
        </div>

        <!-- Description -->
        <div class="flex flex-col gap-1.5">
          <label class="text-xs font-semibold text-black/55">
            Description <span v-if="required" class="text-red-500">*</span>
          </label>
          <input
            :value="item.description ?? ''"
            type="text"
            placeholder="e.g. Clinical diagnostics system"
            :disabled="isLocked(item, 'description')"
            class="rounded-lg border bg-white text-sm text-black placeholder:text-black/30 focus:outline-none focus:ring-2 transition"
            :class="[
              inputHeightCls,
              lockedInputCls,
              errors[index]?.description
                ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
                : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15',
            ]"
            @input="updateField(index, 'description', ($event.target as HTMLInputElement).value)"
            @blur="emit('blur-field', index, 'description')"
          />
          <p v-if="errors[index]?.description" class="text-xs text-red-500">{{ errors[index]?.description }}</p>
        </div>

        <!-- Serial No -->
        <div class="flex flex-col gap-1.5">
          <label class="text-xs font-semibold text-black/55">
            Serial No <span v-if="required" class="text-red-500">*</span>
          </label>
          <PrefixedNumberInput
            :model-value="item.serialNo ?? ''"
            prefix="SN-"
            placeholder="2026-0041"
            numeric-only
            :auto-dash-after="4"
            :max-length="9"
            :disabled="isLocked(item, 'serialNo')"
            :error="!!errors[index]?.serialNo"
            @update:model-value="updateField(index, 'serialNo', $event)"
            @blur="emit('blur-field', index, 'serialNo')"
          />
          <p v-if="errors[index]?.serialNo" class="text-xs text-red-500">{{ errors[index]?.serialNo }}</p>
        </div>

        <!-- SBU Number -->
        <div class="flex flex-col gap-1.5">
          <label class="text-xs font-semibold text-black/55">
            SBU Number <span v-if="required" class="text-red-500">*</span>
          </label>
          <PrefixedNumberInput
            :model-value="item.sbuNumber ?? ''"
            prefix="SBU-"
            placeholder="001"
            numeric-only
            :max-length="3"
            :disabled="isLocked(item, 'sbuNumber')"
            :error="!!errors[index]?.sbuNumber"
            @update:model-value="updateField(index, 'sbuNumber', $event)"
            @blur="emit('blur-field', index, 'sbuNumber')"
          />
          <p v-if="errors[index]?.sbuNumber" class="text-xs text-red-500">{{ errors[index]?.sbuNumber }}</p>
        </div>
      </div>

      <!-- Equipment / Machine Name, Brand, Model -->
      <div class="grid grid-cols-1 md:grid-cols-[2fr_1fr_1fr] gap-4 items-start">
        <!-- Equipment / Machine Name -->
        <div class="flex flex-col gap-1.5">
          <label class="text-xs font-semibold text-black/55">
            Equipment / Machine Name
            <span class="font-normal text-black/40">(Optional for software products)</span>
          </label>
          <input
            :value="item.equipmentName"
            type="text"
            placeholder="e.g., Sysmex XN-1000 Hematology Analyzer"
            :disabled="isLocked(item, 'equipmentName')"
            class="rounded-lg border border-black/12 bg-white text-sm text-black placeholder:text-black/30 focus:outline-none focus:ring-2 focus:border-brand-blue focus:ring-brand-blue/15 transition"
            :class="[inputHeightCls, lockedInputCls]"
            @input="updateField(index, 'equipmentName', ($event.target as HTMLInputElement).value)"
            @blur="emit('blur-field', index, 'equipmentName')"
          />
        </div>

        <!-- Brand -->
        <div class="flex flex-col gap-1.5">
          <label class="text-xs font-semibold text-black/55">
            Brand
            <span v-if="required" class="text-red-500">*</span>
          </label>
          <input
            :value="item.brand"
            type="text"
            placeholder="e.g., Sysmex"
            :disabled="isLocked(item, 'brand')"
            class="rounded-lg border bg-white text-sm text-black placeholder:text-black/30 focus:outline-none focus:ring-2 transition"
            :class="[
              inputHeightCls,
              lockedInputCls,
              errors[index]?.brand
                ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
                : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15',
            ]"
            @input="updateField(index, 'brand', ($event.target as HTMLInputElement).value)"
            @blur="emit('blur-field', index, 'brand')"
          />
          <p v-if="errors[index]?.brand" class="text-xs text-red-500">{{ errors[index]?.brand }}</p>
        </div>

        <!-- Model -->
        <div class="flex flex-col gap-1.5">
          <label class="text-xs font-semibold text-black/55">
            Model
            <span v-if="required" class="text-red-500">*</span>
          </label>
          <input
            :value="item.model"
            type="text"
            placeholder="e.g., XN-1000"
            :disabled="isLocked(item, 'model')"
            class="rounded-lg border bg-white text-sm text-black placeholder:text-black/30 focus:outline-none focus:ring-2 transition"
            :class="[
              inputHeightCls,
              lockedInputCls,
              errors[index]?.model
                ? 'border-red-400 focus:border-red-400 focus:ring-red-200/50'
                : 'border-black/12 focus:border-brand-blue focus:ring-brand-blue/15',
            ]"
            @input="updateField(index, 'model', ($event.target as HTMLInputElement).value)"
            @blur="emit('blur-field', index, 'model')"
          />
          <p v-if="errors[index]?.model" class="text-xs text-red-500">{{ errors[index]?.model }}</p>
        </div>
      </div>
    </div>

    <button
      v-if="modelValue.length < maxItems"
      type="button"
      title="Add another equipment item"
      aria-label="Add another equipment item"
      class="inline-flex items-center gap-1.5 h-9 px-4 rounded-lg border border-[#252578]/20 bg-[#EFF6FF] text-xs font-semibold text-[#252578] hover:bg-[#252578] hover:text-white transition cursor-pointer"
      @click="addRow"
    >
      <Plus class="w-4 h-4" />
      Add Another Item
    </button>
  </div>
</template>
