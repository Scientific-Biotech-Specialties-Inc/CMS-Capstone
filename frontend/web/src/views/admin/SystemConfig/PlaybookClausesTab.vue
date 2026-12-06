<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { BookOpen, History, Pencil, Plus, Search } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { useToast } from '@/composables/useToast'
import { usePlaybookClauses } from '@/composables/usePlaybookClauses'
import { onDomainSync } from '@/composables/useRealtimeSync'
import SortOrderToggle from '@/components/shared/SortOrderToggle.vue'
import { sortByCreatedAt, type SortDirection } from '@/utils/contractSort'
import PlaybookClauseEditDialog from './PlaybookClauseEditDialog.vue'
import PlaybookClauseHistoryDialog from './PlaybookClauseHistoryDialog.vue'
import type { PlaybookClause, PlaybookClauseSavePayload } from '@/types/playbook'

const { success, error: toastError } = useToast()
const {
  clauses,
  history,
  loading,
  loadingHistory,
  saving,
  error,
  fetchClauses,
  fetchHistory,
  createClause,
  updateClause,
} = usePlaybookClauses()

const search = ref('')
const sortDir = ref<SortDirection>('desc')
const showEditDialog = ref(false)
const editingClause = ref<PlaybookClause | null>(null)
const showHistoryDialog = ref(false)
const historyClause = ref<PlaybookClause | null>(null)

const filteredClauses = computed(() => {
  const q = search.value.trim().toLowerCase()
  const list = !q
    ? clauses.value
    : clauses.value.filter(
        c =>
          c.clause_code.toLowerCase().includes(q)
          || c.title.toLowerCase().includes(q)
          || c.category.toLowerCase().includes(q)
          || c.standard_text.toLowerCase().includes(q),
      )
  return sortByCreatedAt(list, sortDir.value, c => c.updated_at, c => c.id)
})

function openAdd() {
  editingClause.value = null
  showEditDialog.value = true
}

function openEdit(clause: PlaybookClause) {
  editingClause.value = clause
  showEditDialog.value = true
}

async function openHistory(clause: PlaybookClause) {
  historyClause.value = clause
  showHistoryDialog.value = true
  try {
    await fetchHistory(clause.id)
  } catch (err) {
    toastError('Failed to load history', err instanceof Error ? err.message : 'Something went wrong.')
  }
}

async function handleSave(payload: PlaybookClauseSavePayload) {
  try {
    if (editingClause.value) {
      await updateClause(editingClause.value.id, payload)
      success('Playbook clause updated', `${editingClause.value.clause_code} saved and recorded in Audit Log.`)
    } else {
      const created = await createClause(payload)
      success('Playbook clause created', `${created.clause_code} added and recorded in Audit Log.`)
    }
    showEditDialog.value = false
  } catch (err) {
    toastError('Save failed', err instanceof Error ? err.message : 'Could not save playbook clause.')
  }
}

onMounted(fetchClauses)

onDomainSync(['playbook'], () => {
  void fetchClauses()
})
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-center justify-between gap-4">
      <div class="flex flex-wrap items-center gap-2.5 flex-1">
        <div class="relative w-full max-w-sm">
          <Search class="h-4 w-4 text-slate-400 absolute left-3 top-3" />
          <input
            v-model="search"
            type="text"
            placeholder="Search clauses by code, category, or text..."
            class="h-10 w-full rounded-lg border border-slate-200 bg-white pl-9 pr-3 text-sm"
          />
        </div>
        <SortOrderToggle v-model="sortDir" />
      </div>
      <Button class="h-10 bg-brand-navy hover:bg-brand-dark text-white" @click="openAdd">
        <Plus class="h-4 w-4 mr-1.5" /> Add Clause
      </Button>
    </div>

    <div v-if="loading && !clauses.length" class="space-y-2 rounded-xl border border-slate-200 bg-white p-4">
      <div v-for="i in 4" :key="i" class="h-16 animate-pulse rounded-lg bg-slate-100" />
    </div>

    <div v-else-if="error" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
      {{ error }}
    </div>

    <div v-else-if="!filteredClauses.length" class="rounded-xl border border-slate-200 bg-white p-8 text-center">
      <BookOpen class="h-8 w-8 text-slate-400 mx-auto mb-2" />
      <p class="text-sm font-semibold text-slate-800">No playbook clauses matched</p>
    </div>

    <div v-else class="divide-y divide-slate-200 rounded-xl border border-slate-200 bg-white">
      <div v-for="clause in filteredClauses" :key="clause.id" class="p-4 flex flex-col lg:flex-row lg:items-start justify-between gap-4">
        <div class="min-w-0 space-y-1.5">
          <div class="flex flex-wrap items-center gap-2">
            <span class="rounded-md bg-slate-100 px-2 py-0.5 text-xs font-bold text-brand-navy">{{ clause.clause_code }}</span>
            <span class="font-semibold text-sm text-slate-900">{{ clause.title }}</span>
            <span class="text-xs text-slate-500">· {{ clause.category }}</span>
            <span
              class="rounded-full border px-2 py-0.5 text-xs font-semibold"
              :class="clause.is_active ? 'border-emerald-200 bg-emerald-50 text-emerald-700' : 'border-slate-200 bg-slate-100 text-slate-600'"
            >
              {{ clause.is_active ? 'Active' : 'Inactive' }}
            </span>
          </div>
          <p class="font-montserrat text-xs text-slate-600 leading-relaxed">{{ clause.standard_text }}</p>
          <p v-if="clause.last_edit_remark" class="font-montserrat text-[11px] text-slate-400">
            Last remark ({{ clause.updated_by_name || 'Admin' }}): "{{ clause.last_edit_remark }}"
          </p>
        </div>

        <div class="flex items-center gap-2 shrink-0">
          <Button variant="outline" size="sm" @click="openHistory(clause)">
            <History class="h-3.5 w-3.5 mr-1" /> History
          </Button>
          <Button variant="outline" size="sm" @click="openEdit(clause)">
            <Pencil class="h-3.5 w-3.5 mr-1" /> Edit
          </Button>
        </div>
      </div>
    </div>

    <PlaybookClauseEditDialog
      v-model:open="showEditDialog"
      :clause="editingClause"
      :saving="saving"
      @save="handleSave"
    />

    <PlaybookClauseHistoryDialog
      v-model:open="showHistoryDialog"
      :clause="historyClause"
      :entries="history"
      :loading="loadingHistory"
    />
  </div>
</template>
