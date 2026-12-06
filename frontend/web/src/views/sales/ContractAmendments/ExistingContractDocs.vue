<script setup lang="ts">
import { FileType2, Lock, Eye, Pencil } from 'lucide-vue-next'
import type { UploadedDoc } from '@/types/contract'

const props = defineProps<{
  docs: UploadedDoc[]
  isContractSigned: boolean
}>()

const emit = defineEmits<{
  preview: [doc: UploadedDoc]
}>()

function isDocSigned(doc: UploadedDoc): boolean {
  return doc.category === 'signed' || doc.category === 'notarized' || Boolean(doc.isPrimary)
}

function canEditDoc(doc: UploadedDoc): boolean {
  return !props.isContractSigned && !isDocSigned(doc)
}

function docStatusLabel(doc: UploadedDoc): string {
  if (doc.category === 'notarized') return 'Notarized'
  if (doc.isPrimary || doc.category === 'signed') return 'Signed'
  if (doc.isCurrentDraft) return 'Current Draft'
  if (doc.category === 'draft') return 'Previous Draft'
  return 'Existing'
}

function docBadgeClass(doc: UploadedDoc): string {
  if (doc.category === 'notarized' || doc.isPrimary || doc.category === 'signed') {
    return 'bg-emerald-50 text-emerald-700 border-emerald-200'
  }
  if (doc.isCurrentDraft) {
    return 'bg-[#2E85D8]/10 text-[#252578] border-[#2E85D8]/25'
  }
  return 'bg-slate-100 text-slate-600 border-slate-200'
}

function formatSizeMB(bytes: number): string {
  return `${(bytes / 1_048_576).toFixed(2)} MB`
}
</script>

<template>
  <div class="space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
      <div>
        <h2 class="text-xs font-semibold text-black/45 uppercase tracking-widest">
          Existing Contract Documents
        </h2>
        <p class="text-xs text-black/40 font-montserrat mt-0.5">
          Existing contract documents are locked and cannot be deleted during an amendment.
          <span v-if="!isContractSigned">
            Open an unsigned document to edit or revise it.
          </span>
        </p>
      </div>
      <span class="inline-flex items-center gap-1.5 rounded-full border border-slate-200 bg-slate-50 px-2.5 py-1 text-[11px] font-medium text-slate-600">
        <Lock class="w-3 h-3 text-slate-500" />
        Read-Only
      </span>
    </div>

    <div v-if="docs.length === 0" class="rounded-lg border border-dashed border-black/10 bg-slate-50/50 px-4 py-6 text-center text-xs text-black/40 font-montserrat">
      No existing documents attached to this contract.
    </div>

    <div v-else class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-4">
      <button
        v-for="doc in docs"
        :key="doc.id || `${doc.name}-${doc.size}`"
        type="button"
        @click="emit('preview', doc)"
        class="group relative flex items-center gap-3 rounded-lg border border-black/10 bg-white p-4 text-left shadow-xs transition hover:border-[#2E85D8] hover:shadow-sm cursor-pointer"
      >
        <div
          class="flex h-11 w-11 shrink-0 items-center justify-center rounded-lg transition-colors"
          :class="doc.type === 'pdf'
            ? 'bg-red-50 text-red-500 group-hover:bg-[#252578] group-hover:text-white'
            : 'bg-blue-50 text-blue-600 group-hover:bg-[#252578] group-hover:text-white'"
        >
          <FileType2 class="w-5 h-5" />
        </div>

        <div class="min-w-0 flex-1">
          <p class="truncate text-sm font-semibold text-slate-900" :title="doc.name">
            {{ doc.name }}
          </p>
          <p class="text-[11px] text-slate-500 font-montserrat mt-0.5">
            {{ formatSizeMB(doc.size) }} · {{ doc.type.toUpperCase() }}
          </p>
          <div class="mt-2 flex flex-wrap items-center gap-1.5">
            <span
              class="inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-[10px] font-medium"
              :class="docBadgeClass(doc)"
            >
              <Lock v-if="isDocSigned(doc)" class="w-2.5 h-2.5" />
              {{ docStatusLabel(doc) }}
            </span>
            <span
              v-if="canEditDoc(doc)"
              class="inline-flex items-center gap-1 rounded-full border border-[#2E85D8]/25 bg-[#2E85D8]/8 px-2 py-0.5 text-[10px] font-medium text-[#2E85D8]"
            >
              <Pencil class="w-2.5 h-2.5" />
              Editable
            </span>
          </div>
        </div>

        <Eye class="w-4 h-4 shrink-0 text-slate-300 group-hover:text-[#252578] transition-colors" />
      </button>
    </div>
  </div>
</template>
