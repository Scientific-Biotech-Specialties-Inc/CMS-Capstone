<script setup lang="ts">
import { computed } from 'vue'
import { Package, Plus, RefreshCw } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import {
  Dialog,
  DialogContent,
  DialogDescription,
  DialogFooter,
  DialogHeader,
  DialogTitle,
} from '@/components/ui/dialog'
import { MAX_EQUIPMENT_ITEMS, type CatalogProduct } from '@/composables/usePrsContractHandoff'

const props = withDefaults(defineProps<{
  open: boolean
  product: CatalogProduct | null
  existingCount: number
  maxItems?: number
  firstItemLabel?: string
  duplicateRowIndex?: number
}>(), {
  maxItems: MAX_EQUIPMENT_ITEMS,
  firstItemLabel: '',
  duplicateRowIndex: -1,
})

const emit = defineEmits<{
  'update:open': [value: boolean]
  'add-row': []
  'replace-first': []
}>()

const atRowLimit = computed(() => props.existingCount >= props.maxItems)
const isDuplicate = computed(() => props.duplicateRowIndex >= 0)

function close() {
  emit('update:open', false)
}
</script>

<template>
  <Dialog :open="open" @update:open="emit('update:open', $event)">
    <DialogContent class="sm:max-w-[520px] rounded-2xl border-0 p-8 shadow-2xl font-poppins space-y-6">
      <DialogHeader class="items-center text-center space-y-3">
        <div class="mx-auto mb-1 inline-flex size-12 items-center justify-center rounded-2xl bg-[#EFF6FF] text-[#252578] border border-[#2E85D8]/20">
          <Package class="size-6" />
        </div>
        <DialogTitle class="text-center text-lg font-bold text-slate-800">
          {{ isDuplicate ? 'Product Already in List' : 'Add Product to Equipment List' }}
        </DialogTitle>
        <DialogDescription class="text-center text-xs font-montserrat text-slate-500 leading-relaxed max-w-[420px] mx-auto">
          <template v-if="isDuplicate">
            <strong class="font-semibold text-slate-700">{{ product?.productName }}</strong>
            <span v-if="product?.productCode" class="font-mono text-slate-600"> ({{ product.productCode }})</span>
            is already listed as <strong class="font-semibold text-slate-700">Item {{ duplicateRowIndex + 1 }}</strong>.
            Choose whether to add another copy as a new row or replace Item 1<span v-if="firstItemLabel"> ({{ firstItemLabel }})</span>.
          </template>
          <template v-else>
            All existing item rows already contain details. Choose whether to add
            <strong class="font-semibold text-slate-700">{{ product?.productName }}</strong>
            <span v-if="product?.productCode" class="font-mono text-slate-600"> ({{ product.productCode }})</span>
            as a new row or replace the first item<span v-if="firstItemLabel"> ({{ firstItemLabel }})</span>.
          </template>
        </DialogDescription>
      </DialogHeader>

      <div
        v-if="atRowLimit"
        role="status"
        class="rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-xs text-amber-800 font-montserrat text-center"
      >
        Maximum of {{ maxItems }} item rows reached. Replace the first item or remove an existing row first.
      </div>

      <DialogFooter class="flex flex-col-reverse sm:flex-row sm:justify-center gap-3 pt-2">
        <Button
          type="button"
          variant="outline"
          class="h-10 px-5 rounded-xl border-slate-200 text-slate-600 hover:text-slate-900 focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#2E85D8]/40"
          @click="close"
        >
          Cancel
        </Button>
        <Button
          type="button"
          variant="outline"
          class="h-10 px-5 rounded-xl border-[#252578]/25 text-[#252578] hover:bg-[#EFF6FF] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#2E85D8]/40"
          @click="emit('replace-first')"
        >
          <RefreshCw class="size-3.5" />
          Replace First Item
        </Button>
        <Button
          type="button"
          :disabled="atRowLimit"
          class="h-10 px-5 rounded-xl bg-[#252578] text-white hover:bg-[#1E1E63] focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-[#2E85D8]/40"
          @click="emit('add-row')"
        >
          <Plus class="size-3.5" />
          Add to New Row
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
