<script setup lang="ts">
import { ArrowLeft, CheckCircle, FileText, XCircle } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import DocumentIntegrityBadge from '@/components/shared/DocumentIntegrityBadge.vue'
import type { ContractWorkflowStatus } from '@/types/contract'

export interface ExecutionReviewDocItem {
  id: string
  name: string
  badge: string
  badgeClass: string
  subtext: string
}

defineProps<{
  contractTitle: string
  contractCode: string
  stage: ContractWorkflowStatus | null
  submittedBy?: string | null
  submittedAt?: string | null
  documents: ExecutionReviewDocItem[]
  activeDocId: string
  canConfirm: boolean
  submitting: boolean
}>()

defineEmits<{
  back: []
  selectDoc: [docId: string]
  confirm: []
  return: []
}>()
</script>

<template>
  <header class="rounded-2xl border border-slate-200 bg-white p-4 sm:p-5 shadow-sm space-y-4 font-poppins">
    <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
      <!-- Left: Back + Title + Submitter Meta -->
      <div class="flex items-start gap-3 min-w-0">
        <Button
          type="button"
          variant="outline"
          size="icon"
          aria-label="Back to contract"
          class="size-9 shrink-0 rounded-lg border-slate-200 text-brand-navy hover:bg-slate-50"
          :disabled="submitting"
          @click="$emit('back')"
        >
          <ArrowLeft class="size-4" />
        </Button>

        <div class="min-w-0 space-y-1">
          <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-lg sm:text-xl font-bold text-slate-900 truncate">
              {{ contractTitle }}
            </h1>
            <span class="rounded-md bg-slate-100 px-2 py-0.5 text-[11px] font-mono font-semibold text-slate-600">
              {{ contractCode }}
            </span>
            <span
              v-if="stage"
              class="inline-flex items-center rounded-full border border-blue-200 bg-blue-50 px-2.5 py-0.5 text-xs font-semibold text-brand-navy"
            >
              {{ stage }}
            </span>
          </div>

          <p class="text-xs font-montserrat text-slate-500">
            <span v-if="submittedBy">Submitted by <strong class="text-slate-700">{{ submittedBy }}</strong></span>
            <span v-else>Execution document submitted for review</span>
            <span v-if="submittedAt"> · {{ new Date(submittedAt).toLocaleString() }}</span>
          </p>
        </div>
      </div>

      <!-- Upper-Right: Confirm / Return Submission Buttons -->
      <div v-if="canConfirm" class="flex flex-wrap items-center gap-2.5 shrink-0 lg:justify-end">
        <Button
          type="button"
          variant="outline"
          size="sm"
          data-testid="return-submission-btn"
          :disabled="submitting"
          class="h-10 px-4 border-red-200 text-red-600 hover:bg-red-50 hover:text-red-700 font-semibold"
          @click="$emit('return')"
        >
          <XCircle class="size-4" />
          Return Submission
        </Button>
        <Button
          type="button"
          size="sm"
          data-testid="confirm-submission-btn"
          :disabled="submitting"
          class="h-10 px-5 bg-emerald-600 hover:bg-emerald-700 text-white font-semibold shadow-sm"
          @click="$emit('confirm')"
        >
          <CheckCircle class="size-4" />
          Confirm Submission
        </Button>
      </div>
    </div>

    <!-- Document Switcher + Integrity Proof Row -->
    <div
      v-if="documents.length"
      class="flex flex-wrap items-center justify-between gap-3 border-t border-slate-100 pt-3"
    >
      <div class="flex items-center gap-1.5 overflow-x-auto max-w-full" role="tablist" aria-label="Review documents">
        <button
          v-for="doc in documents"
          :key="doc.id"
          type="button"
          role="tab"
          :aria-selected="activeDocId === doc.id"
          class="inline-flex items-center gap-2 rounded-lg border px-3 py-1.5 text-xs font-semibold transition-all whitespace-nowrap shrink-0 cursor-pointer"
          :class="activeDocId === doc.id
            ? 'border-brand-navy bg-brand-navy text-white shadow-xs'
            : 'border-slate-200 bg-slate-50 text-slate-700 hover:border-brand-blue/50 hover:bg-white'"
          @click="$emit('selectDoc', doc.id)"
        >
          <FileText class="size-3.5 shrink-0" />
          <span class="max-w-[180px] truncate">{{ doc.name }}</span>
          <span
            class="rounded-full border px-2 py-0.5 text-[10px] font-semibold"
            :class="activeDocId === doc.id ? 'border-white/25 bg-white/15 text-white' : doc.badgeClass"
          >
            {{ doc.badge }}
          </span>
        </button>
      </div>

      <DocumentIntegrityBadge v-if="activeDocId" :document-id="activeDocId" />
    </div>
  </header>
</template>
