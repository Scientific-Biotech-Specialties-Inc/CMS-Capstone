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
}>(), {
  maxItems: MAX_EQUIPMENT_ITEMS,
  firstItemLabel: '',
})

const emit = defineEmits<{
  'update:open': [value: boolean]
  'add-row': []
  'replace-first': []
}>()

const atRowLimit = computed(() => props.existingCount >= props.maxItems)

function close() {
  emit('update:open', false)
}
</script>

<template>
  <Dialog :open="open" @update:open="emit('update:open', $event)">
    <DialogContent class="sm:max-w-[460px] rounded-2xl border-0 p-6 shadow-2xl font-poppins">
      <DialogHeader class="items-center text-center space-y-2">
        <div class="mx-auto mb-2 inline-flex size-12 items-center justify-center rounded-2xl bg-blue-50 text-brand-navy border border-blue-100">
          <Package class="size-6" />
        </div>
        <DialogTitle class="text-center text-lg font-bold text-slate-800">
          Add Product to Equipment List
        </DialogTitle>
        <DialogDescription class="text-center text-xs font-montserrat text-slate-500 leading-relaxed">
          All existing equipment rows already contain details. Choose whether to add
          <strong class="font-semibold text-slate-700">{{ product?.productName }}</strong>
          <span v-if="product?.productCode" class="font-mono text-slate-600"> ({{ product.productCode }})</span>
          as a new row or replace the first item<span v-if="firstItemLabel"> ({{ firstItemLabel }})</span>.
        </DialogDescription>
      </DialogHeader>

      <div
        v-if="atRowLimit"
        role="status"
        class="rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-800 font-montserrat"
      >
        Maximum of {{ maxItems }} equipment rows reached. Replace the first item or remove an existing row first.
      </div>

      <DialogFooter class="flex flex-col-reverse sm:flex-row sm:justify-end gap-2 pt-2">
        <Button
          type="button"
          variant="outline"
          class="h-10 rounded-xl border-slate-200 text-slate-600 hover:text-slate-900"
          @click="close"
        >
          Cancel
        </Button>
        <Button
          type="button"
          variant="outline"
          class="h-10 rounded-xl border-brand-navy/25 text-brand-navy hover:bg-blue-50"
          @click="emit('replace-first')"
        >
          <RefreshCw class="size-3.5" />
          Replace First Item
        </Button>
        <Button
          type="button"
          :disabled="atRowLimit"
          class="h-10 rounded-xl bg-brand-navy text-white hover:bg-brand-dark"
          @click="emit('add-row')"
        >
          <Plus class="size-3.5" />
          Add to New Row
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
