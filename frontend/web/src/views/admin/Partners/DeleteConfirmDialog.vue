<script setup lang="ts">
import { AlertTriangle } from 'lucide-vue-next'
import { Dialog, DialogContent, DialogHeader, DialogTitle, DialogDescription, DialogFooter } from '@/components/ui/dialog'
import { Button } from '@/components/ui/button'
import type { Partner, TabKey } from '@/types/partner'

defineProps<{ open: boolean; partner: Partner | null; activeTab: TabKey }>()
defineEmits<{ 'update:open': [v: boolean]; confirm: [] }>()
</script>

<template>
  <Dialog :open="open" @update:open="$emit('update:open', $event)">
    <DialogContent class="max-w-sm px-6 py-6" @pointer-down-outside="$emit('update:open', false)">
      <DialogHeader class="text-center space-y-2">
        <div class="mx-auto mb-2 w-12 h-12 rounded-2xl bg-red-50 flex items-center justify-center shrink-0">
          <AlertTriangle class="w-6 h-6 text-red-500" />
        </div>
        <DialogTitle class="text-center text-base font-semibold text-black">Delete {{ activeTab === 'partners' ? 'Partner' : 'Supplier' }}</DialogTitle>
        <DialogDescription class="text-center text-sm text-black/55 leading-relaxed">
          Are you sure you want to remove
          <span class="font-semibold text-black">{{ partner?.name }}</span>?
          This action cannot be undone.
        </DialogDescription>
      </DialogHeader>
      <DialogFooter class="gap-2 mt-6">
        <Button variant="outline" class="border-black/12 text-black/60 hover:text-black"
          @click="$emit('update:open', false)">
          Cancel
        </Button>
        <Button class="bg-red-500 hover:bg-red-600 text-white" @click="$emit('confirm')">
          Delete
        </Button>
      </DialogFooter>
    </DialogContent>
  </Dialog>
</template>
