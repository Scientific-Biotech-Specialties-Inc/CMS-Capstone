<script setup lang="ts">
import { History } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import type { PlaybookClause, PlaybookClauseAuditEntry } from '@/types/playbook'

defineProps<{
  open: boolean
  clause: PlaybookClause | null
  entries: PlaybookClauseAuditEntry[]
  loading?: boolean
}>()

const emit = defineEmits<{
  'update:open': [val: boolean]
}>()
</script>

<template>
  <Dialog :open="open" @update:open="val => emit('update:open', val)">
    <DialogContent class="max-w-lg rounded-2xl p-6 max-h-[85vh] overflow-y-auto">
      <DialogHeader class="text-center">
        <div class="mx-auto mb-4 flex h-12 w-12 items-center justify-center rounded-2xl bg-brand-navy/8 text-brand-navy">
          <History class="h-6 w-6" />
        </div>
        <DialogTitle class="text-center text-lg font-bold text-slate-900">
          Audit History · {{ clause?.clause_code }}
        </DialogTitle>
        <DialogDescription class="text-center font-montserrat text-xs text-slate-600">
          {{ clause?.title }}
        </DialogDescription>
      </DialogHeader>

      <div v-if="loading" class="mt-3 space-y-2">
        <div v-for="i in 3" :key="i" class="h-14 animate-pulse rounded-lg bg-slate-100" />
      </div>

      <p v-else-if="!entries.length" class="mt-4 rounded-xl border border-slate-200 bg-slate-50 p-4 text-xs text-slate-600">
        No admin edits have been recorded for this clause yet.
      </p>

      <ul v-else class="mt-4 space-y-3">
        <li v-for="entry in entries" :key="entry.audit_id" class="rounded-xl border border-slate-200 bg-white p-3.5 text-xs space-y-1.5">
          <div class="flex flex-wrap items-center justify-between gap-2">
            <span class="font-semibold text-slate-900">
              {{ entry.user_name || 'Admin' }} ({{ entry.user_role || 'Admin' }})
            </span>
            <span class="font-montserrat text-[11px] text-slate-400">
              {{ new Date(entry.performed_at).toLocaleString() }}
            </span>
          </div>
          <p v-if="entry.new_data?.remark" class="text-slate-700">
            <strong>Remark:</strong> "{{ entry.new_data.remark }}"
          </p>
          <p v-if="entry.old_data?.standard_text && entry.old_data.standard_text !== entry.new_data?.standard_text" class="text-slate-500">
            Updated standard clause text.
          </p>
        </li>
      </ul>

      <div class="mt-4 flex justify-end">
        <Button type="button" variant="outline" @click="emit('update:open', false)">Close</Button>
      </div>
    </DialogContent>
  </Dialog>
</template>
