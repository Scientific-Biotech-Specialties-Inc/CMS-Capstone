<script setup lang="ts">
import { ref, computed, onMounted, onUnmounted } from 'vue'
import { useRouter } from 'vue-router'
import { ArrowLeft, Sparkles, Loader2, Trash2 } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import ConfirmationDialog from '@/components/shared/ConfirmationDialog.vue'
import { useToast } from '@/composables/useToast'
import { useAuth } from '@/composables/useAuth'
import { useVendorSuggestions } from '@/composables/useVendorSuggestions'
import VendorSuggestionCard from './VendorSuggestionCard.vue'
import SermsSuggestedVendorsSection from './SermsSuggestedVendorsSection.vue'

// Feature 3, Page 1: request a suggestion batch (industry/region hint),
// poll until the async Gemini pipeline completes, then let the Admin
// multi-select candidates before proceeding to the review/tabs page.
const router = useRouter()
const { success, error } = useToast()
const { role } = useAuth()
const { batch, loading, requesting, requestError, requestSuggestions, fetchBatch, fetchLatestBatch, decideCandidate } = useVendorSuggestions()

function roleBase(): string {
  if (role.value === 'Manager') return '/manager'
  if (['Sales', 'Employee', 'Finance'].includes(role.value ?? '')) return '/sales'
  return '/admin'
}

function goBack() {
  router.push(`${roleBase()}/partners`)
}

const industryHint = ref('')
const regionHint = ref('')
const hintError = ref<string | null>(null)
const selectedIds = ref<number[]>([])
const deleteDialogOpen = ref(false)
const deleting = ref(false)

let pollTimer: ReturnType<typeof setInterval> | null = null

function stopPolling() {
  if (pollTimer) {
    clearInterval(pollTimer)
    pollTimer = null
  }
}

function startPolling() {
  stopPolling()
  pollTimer = setInterval(async () => {
    if (!batch.value) return
    if (batch.value.status === 'pending') {
      await fetchBatch(batch.value.id)
    } else {
      stopPolling()
    }
  }, 2500)
}

onMounted(async () => {
  await fetchLatestBatch()
  if (batch.value?.status === 'pending') {
    startPolling()
  } else if (batch.value?.status === 'failed') {
    // Hide historical failures on initial load for a clean slate
    batch.value = null
  }
})

onUnmounted(stopPolling)

async function handleRequest() {
  const trimmedIndustry = industryHint.value.trim()
  const trimmedRegion = regionHint.value.trim()
  hintError.value = null

  if (!trimmedIndustry && !trimmedRegion) {
    hintError.value = 'Please enter an industry hint or select a region before requesting suggestions.'
    return
  }
  if (trimmedIndustry && trimmedIndustry.length < 2) {
    hintError.value = 'Industry hint must be at least 2 characters.'
    return
  }

  selectedIds.value = []
  const ok = await requestSuggestions(trimmedIndustry, trimmedRegion)
  if (!ok) {
    error('Request failed', requestError.value || 'Could not request AI vendor suggestions. Please try again.')
    return
  }
  startPolling()
}

function toggleCandidate(id: number) {
  const i = selectedIds.value.indexOf(id)
  if (i >= 0) selectedIds.value.splice(i, 1)
  else selectedIds.value.push(id)
}

const pendingCandidates = computed(() =>
  (batch.value?.candidates ?? []).filter(c => c.decision === 'pending')
)

function proceedToReview() {
  if (selectedIds.value.length === 0 || !batch.value) return
  router.push({
    path: `${roleBase()}/vendor-suggestions/review`,
    query: { batchId: String(batch.value.id), candidateIds: selectedIds.value.join(',') },
  })
}

const allSelected = computed(() => 
  pendingCandidates.value.length > 0 &&
  pendingCandidates.value.every(c => selectedIds.value.includes(c.id))
)

function toggleSelectAll() {
  if (allSelected.value) {
    selectedIds.value = []
  } else {
    selectedIds.value = pendingCandidates.value.map(c => c.id)
  }
}

function openDeleteDialog() {
  if (selectedIds.value.length === 0) return
  deleteDialogOpen.value = true
}

async function confirmDeleteSelected() {
  if (selectedIds.value.length === 0 || deleting.value) return
  deleting.value = true
  try {
    const idsToDelete = [...selectedIds.value]
    const results = await Promise.all(
      idsToDelete.map(async id => ({ id, res: await decideCandidate(id, 'dismissed') }))
    )

    const deletedIds = new Set(results.filter(r => r.res.ok).map(r => r.id))
    const failedCount = results.length - deletedIds.size

    if (batch.value && deletedIds.size > 0) {
      batch.value.candidates.forEach(c => {
        if (deletedIds.has(c.id)) c.decision = 'dismissed'
      })
    }

    selectedIds.value = selectedIds.value.filter(id => !deletedIds.has(id))
    deleteDialogOpen.value = false

    if (failedCount === 0) {
      success(
        'Suggestions deleted',
        `${deletedIds.size} vendor ${deletedIds.size === 1 ? 'suggestion has' : 'suggestions have'} been deleted.`
      )
    } else if (deletedIds.size > 0) {
      error(
        'Partially deleted',
        `Deleted ${deletedIds.size}, but ${failedCount} could not be deleted. Please try again.`
      )
    } else {
      error('Delete failed', 'Could not delete the selected vendor suggestions. Please try again.')
    }
  } finally {
    deleting.value = false
  }
}
</script>

<template>
  <div class="p-8 space-y-6">

    <div class="flex items-center gap-4">
      <button @click="goBack"
        class="flex items-center justify-center w-9 h-9 rounded-lg border border-black/10 bg-white hover:bg-black/4 text-black/50 hover:text-black transition shrink-0">
        <ArrowLeft class="w-4 h-4" />
      </button>
      <div class="flex-1">
        <h1 class="text-xl font-semibold text-black flex items-center gap-2">
          <Sparkles class="w-5 h-5 text-brand-blue" /> AI Vendor Suggestions
        </h1>
        <p class="text-sm text-black/40 mt-0.5">Gemini-suggested candidate Philippine business partners/suppliers for SBSI. Review and edit before saving.</p>
      </div>
    </div>

    <!-- Request form -->
    <div class="bg-white rounded-lg border border-black/8 shadow-sm p-6">
      <div class="flex flex-wrap items-baseline justify-between gap-2 mb-4">
        <h2 class="text-xs font-semibold text-black/40 uppercase tracking-widest">Suggestion Criteria</h2>
        <p class="text-xs text-black/40 font-montserrat">Enter an industry hint or choose a region <span class="text-[#EF4444]">*</span></p>
      </div>
      <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
        <div class="flex flex-col gap-1.5">
          <label class="text-xs font-semibold text-black/55">Industry Hint</label>
          <input v-model="industryHint" @input="hintError = null" type="text" placeholder="e.g. clinical diagnostics"
            class="h-9 rounded-lg border border-black/12 px-3 text-sm placeholder:text-black/25 focus:outline-none focus:ring-2 focus:border-brand-blue focus:ring-brand-blue/15 transition" />
        </div>
        <div class="flex flex-col gap-1.5">
          <label class="text-xs font-semibold text-black/55">Region Hint</label>
          <Select v-model="regionHint" @update:model-value="hintError = null">
            <SelectTrigger class="h-9 rounded-lg text-sm border-black/12"><SelectValue placeholder="Any region" /></SelectTrigger>
            <SelectContent>
              <SelectItem value="Luzon">Luzon</SelectItem>
              <SelectItem value="Visayas">Visayas</SelectItem>
              <SelectItem value="Mindanao">Mindanao</SelectItem>
            </SelectContent>
          </Select>
        </div>
        <div class="flex items-end">
          <Button :disabled="requesting" @click="handleRequest" class="h-9 px-5 text-sm bg-brand-navy hover:bg-brand-dark text-white w-full">
            <Loader2 v-if="requesting" class="w-4 h-4 animate-spin mr-1" />
            {{ requesting ? 'Requesting…' : 'Get Suggestions' }}
          </Button>
        </div>
      </div>
      <p v-if="hintError" role="alert" class="mt-2.5 text-xs text-[#EF4444] font-montserrat">{{ hintError }}</p>
    </div>

    <!-- Results -->
    <div v-if="loading && !batch" class="text-center py-16 text-sm text-black/35">Loading…</div>

    <div v-else-if="batch?.status === 'pending'" class="flex flex-col items-center gap-3 py-16 text-black/35">
      <Loader2 class="w-8 h-8 animate-spin text-brand-blue" />
      <p class="text-sm font-medium">Gemini is generating candidate suggestions…</p>
    </div>

    <div v-else-if="batch?.status === 'failed'" class="text-center py-16 text-sm text-red-500">
      The suggestion request failed. Please try again.
    </div>

    <template v-else-if="batch && pendingCandidates.length > 0">
      <div class="flex items-center justify-between">
        <div class="flex items-baseline gap-4">
          <h2 class="text-sm font-semibold text-black">Suggested Candidates ({{ pendingCandidates.length }})</h2>
          <button @click="toggleSelectAll" class="text-xs font-medium text-brand-blue hover:text-brand-navy transition-colors">
            {{ allSelected ? 'Deselect All' : 'Select All' }}
          </button>
        </div>
        <div class="flex items-center gap-2">
          <Button
            variant="outline"
            :disabled="selectedIds.length === 0 || deleting"
            @click="openDeleteDialog"
            class="h-9 px-4 text-sm border-[#EF4444]/30 text-[#EF4444] hover:bg-[#FEF2F2] hover:text-[#DC2626] disabled:opacity-40"
          >
            <Trash2 class="w-4 h-4 mr-1.5" />
            Delete Selected ({{ selectedIds.length }})
          </Button>
          <Button :disabled="selectedIds.length === 0 || deleting" @click="proceedToReview" class="h-9 px-5 text-sm bg-brand-navy hover:bg-brand-dark text-white disabled:opacity-40">
            Accept Selected ({{ selectedIds.length }})
          </Button>
        </div>
      </div>
      <div class="grid grid-cols-1 md:grid-cols-2 gap-3">
        <VendorSuggestionCard
          v-for="c in pendingCandidates"
          :key="c.id"
          :candidate="c"
          :selected="selectedIds.includes(c.id)"
          @toggle="toggleCandidate(c.id)"
        />
      </div>
    </template>

    <div v-else-if="batch" class="text-center py-16 text-sm text-black/35">
      No pending candidates in this batch — request a new suggestion above.
    </div>

    <SermsSuggestedVendorsSection />

    <ConfirmationDialog
      v-model:open="deleteDialogOpen"
      variant="destructive"
      :loading="deleting"
      :title="`Delete ${selectedIds.length} Selected ${selectedIds.length === 1 ? 'Suggestion' : 'Suggestions'}?`"
      :description="`Are you sure you want to delete ${selectedIds.length === 1 ? 'this selected AI vendor suggestion' : `these ${selectedIds.length} selected AI vendor suggestions`}? This will remove ${selectedIds.length === 1 ? 'it' : 'them'} from your pending list.`"
      confirm-label="Delete"
      @confirm="confirmDeleteSelected"
    />
  </div>
</template>
