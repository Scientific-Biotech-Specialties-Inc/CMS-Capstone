<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ExternalLink, FileText, GitBranch } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import type { ExecutionAction, ExecutionEvent, ExecutionState } from '@/composables/useContractExecution'

const props = withDefaults(defineProps<{
  contractId: string
  state: ExecutionState | null
  loading: boolean
  loadError: string
  submitLabel: string
  embedded?: boolean
}>(), {
  embedded: false,
})
defineEmits<{ executionAction: [action: ExecutionAction]; retry: [] }>()
const route = useRoute()
const router = useRouter()
const showHistory = ref(false)
const lastReturn = computed(() => {
  const current = props.state
  const latest = current?.history.find(event => event.action === 'submit' && event.stage === current.stage
    && event.draft_document_id === current.draft_document_id)
  return latest?.state === 'returned' ? latest.reason : null
})
const reviewerRoles = computed(() => new Intl.ListFormat(undefined, { type: 'disjunction' })
  .format(props.state?.pending?.reviewer_roles ?? []))
const pendingReviewDocumentId = computed(() => {
  const pending = props.state?.pending
  if (!pending) return null
  return pending.review_document_id || pending.document_id || pending.draft_document_id || props.state?.draft_document_id || null
})
const pendingReviewLabel = computed(() => {
  const pending = props.state?.pending
  if (!pending) return 'Review Document'
  if (pending.document_category === 'notarized' || pending.stage === 'Signed') return 'Review Notarized PDF'
  if (pending.document_category === 'signed' || pending.stage === 'For Signing') return 'Review Signed PDF'
  return 'Review Draft PDF'
})

const unsignedDocumentId = computed(() =>
  props.state?.pending?.draft_document_id || props.state?.draft_document_id || null
)

const submittedDocumentId = computed(() => {
  const docId = props.state?.pending?.review_document_id || props.state?.pending?.document_id || null
  return docId && docId !== unsignedDocumentId.value ? docId : null
})

const submittedDocumentLabel = computed(() => {
  const pending = props.state?.pending
  if (pending?.document_category === 'notarized' || pending?.stage === 'Signed') return 'Notarized Version'
  return 'Signed Version'
})

function documentUrl(documentId?: string | null) {
  if (!documentId) return ''
  const portal = route.path.split('/')[1]
  return router.resolve(`/${portal}/contracts/${props.contractId}/documents/${documentId}`).href
}

function eventDocumentId(event: ExecutionEvent) {
  return event.review_document_id || event.document_id || event.draft_document_id || null
}

function eventTitle(event: ExecutionEvent) {
  if (event.action === 'submit') return event.stage
  return { pause: 'Revision Requested', resume: 'Workflow Resumed', revise: 'Revised Draft Resubmitted', confirm: 'Submission Confirmed', return: 'Submission Returned' }[event.action]
}

function eventStatusBadge(event: ExecutionEvent): { label: string; cls: string } {
  if (event.action === 'submit') {
    const map: Record<string, { label: string; cls: string }> = {
      confirmed: { label: 'Confirmed', cls: 'bg-emerald-50 text-emerald-700 border-emerald-200' },
      pending: { label: 'Awaiting Confirmation', cls: 'bg-amber-50 text-amber-800 border-amber-200' },
      returned: { label: 'Returned', cls: 'bg-red-50 text-red-700 border-red-200' },
      superseded: { label: 'Superseded', cls: 'bg-slate-100 text-slate-600 border-slate-200' },
      recorded: { label: 'Submitted', cls: 'bg-blue-50 text-brand-navy border-blue-200' },
    }
    return map[event.state] ?? { label: 'Submitted', cls: 'bg-slate-100 text-slate-700 border-slate-200' }
  }
  const actionMap: Record<string, { label: string; cls: string }> = {
    confirm: { label: 'Confirmed', cls: 'bg-emerald-50 text-emerald-700 border-emerald-200' },
    return: { label: 'Returned', cls: 'bg-red-50 text-red-700 border-red-200' },
    pause: { label: 'Paused', cls: 'bg-amber-50 text-amber-800 border-amber-200' },
    resume: { label: 'Resumed', cls: 'bg-blue-50 text-brand-navy border-blue-200' },
    revise: { label: 'Resubmitted', cls: 'bg-blue-50 text-brand-navy border-blue-200' },
  }
  return actionMap[event.action] ?? { label: 'Recorded', cls: 'bg-slate-100 text-slate-700 border-slate-200' }
}
</script>

<template>
  <section
    v-if="loading || loadError || state?.enabled"
    aria-labelledby="execution-title"
    :class="embedded ? 'space-y-4 font-poppins' : 'rounded-xl border border-slate-200 bg-white p-4 sm:p-6 space-y-4 font-poppins'"
  >
    <div class="flex items-center justify-between gap-2">
      <div class="flex items-center gap-2">
        <GitBranch class="size-4 text-brand-blue" />
        <h2 id="execution-title" class="text-sm font-semibold text-slate-900">Execution Details</h2>
      </div>
      <span
        v-if="state?.stage"
        class="inline-flex items-center px-2.5 py-0.5 rounded-full text-xs font-semibold bg-blue-50 text-brand-navy border border-blue-100"
      >
        {{ state.stage }}
      </span>
    </div>

    <div v-if="loading" role="status" aria-label="Loading execution workflow" class="grid grid-cols-2 gap-2 sm:grid-cols-3">
      <div v-for="placeholder in 3" :key="placeholder" class="h-8 animate-pulse rounded-lg bg-slate-100" />
    </div>

    <div v-else-if="loadError" class="flex flex-wrap items-center justify-between gap-3 rounded-lg border border-red-200 bg-red-50/70 p-3">
      <p role="alert" class="text-xs font-medium text-red-700">{{ loadError }}</p>
      <Button variant="outline" size="sm" @click="$emit('retry')">Retry</Button>
    </div>

    <template v-else-if="state">
      <p v-if="!state.stage" class="text-xs text-slate-500 font-montserrat">Execution starts after final internal approval.</p>

      <div
        v-if="state.paused || state.awaiting_confirmation || lastReturn"
        role="status"
        class="rounded-xl border border-amber-200 bg-amber-50/80 p-4 text-xs text-amber-950 space-y-2"
      >
        <div class="flex items-center justify-between gap-2">
          <p v-if="state.paused" class="font-semibold text-sm">Revision Required</p>
          <p v-else-if="state.awaiting_confirmation" class="font-semibold text-sm">Awaiting Confirmation</p>
          <p v-else class="font-semibold text-sm whitespace-pre-wrap">Submission Returned · {{ lastReturn }}</p>
        </div>
        <p v-if="state.pending" class="font-montserrat text-amber-900/90">
          <span v-if="state.pending.submitted_by_name">Submitted by {{ state.pending.submitted_by_name }} · </span>
          <time :datetime="state.pending.created_at">{{ new Date(state.pending.created_at).toLocaleString() }}</time>
        </p>
        <p v-if="reviewerRoles" class="mt-2">Waiting for {{ reviewerRoles }} to confirm.</p>
        <div v-if="submittedDocumentId || (unsignedDocumentId && (state.awaiting_confirmation || state.paused))" class="mt-3 flex flex-wrap gap-2">
          <a
            v-if="submittedDocumentId"
            :href="documentUrl(submittedDocumentId)"
            target="_blank"
            rel="noopener"
            class="inline-flex items-center gap-1.5 rounded-md border border-amber-300 bg-white px-2.5 py-1 text-xs font-semibold text-brand-navy hover:border-brand-blue transition-colors"
          >
            <FileText class="size-3.5" />
            <span>{{ submittedDocumentLabel }}</span>
            <ExternalLink class="size-3 opacity-70" />
          </a>
          <a
            v-if="unsignedDocumentId"
            :href="documentUrl(unsignedDocumentId)"
            target="_blank"
            rel="noopener"
            class="inline-flex items-center gap-1.5 rounded-md border border-amber-300 bg-white px-2.5 py-1 text-xs font-semibold text-brand-navy hover:border-brand-blue transition-colors"
          >
            <FileText class="size-3.5" />
            <span>Unsigned Version</span>
            <ExternalLink class="size-3 opacity-70" />
          </a>
        </div>
      </div>

      <div class="flex flex-wrap gap-2 empty:hidden">
        <Button v-if="state.allowed.submit" size="sm" class="bg-brand-navy text-white hover:bg-brand-dark" @click="$emit('executionAction', 'submit')">{{ submitLabel }}</Button>
        <Button v-if="state.allowed.confirm" size="sm" class="bg-emerald-600 text-white hover:bg-emerald-700" @click="$emit('executionAction', 'confirm')">Confirm Submission</Button>
        <Button v-if="state.allowed.confirm" size="sm" variant="outline" @click="$emit('executionAction', 'return')">Return Submission</Button>
        <Button v-if="state.allowed.pause" size="sm" variant="outline" @click="$emit('executionAction', 'pause')">Request Revision</Button>
        <Button v-if="state.allowed.revise" size="sm" class="bg-brand-navy text-white hover:bg-brand-dark" @click="$emit('executionAction', 'revise')">Resubmit for Approval</Button>
        <Button v-if="state.allowed.resume" size="sm" variant="outline" @click="$emit('executionAction', 'resume')">Resume Workflow</Button>
      </div>

      <div v-if="state.history.length" class="border-t border-slate-200 pt-4">
        <button
          type="button"
          @click="showHistory = !showHistory"
          class="w-full flex items-center justify-between text-left rounded-lg px-2 py-1.5 -mx-2 hover:bg-slate-50 transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-blue/30"
        >
          <span class="inline-flex items-center gap-2 text-xs font-semibold text-brand-navy">
            <Clock class="size-3.5 text-brand-blue" />
            <span>Execution History ({{ state.history.length }})</span>
          </span>
          <ChevronDown class="size-4 text-slate-400 transition-transform duration-200" :class="showHistory ? 'rotate-180' : ''" />
        </button>

        <ol v-if="showHistory" class="mt-3 space-y-3 border-l-2 border-slate-200 pl-4 ml-1">
          <li v-for="event in state.history" :key="event.id" class="relative rounded-lg border border-slate-200/80 bg-slate-50/50 p-3 text-xs space-y-1.5">
            <span class="absolute -left-[21px] top-4 h-2.5 w-2.5 rounded-full bg-white border-2 border-brand-blue" />
            <div class="flex flex-wrap items-center justify-between gap-2">
              <p class="font-semibold text-slate-900">{{ eventTitle(event) }}</p>
              <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-semibold border" :class="eventStatusBadge(event).cls">
                {{ eventStatusBadge(event).label }}
              </span>
            </div>
            <p class="text-[11px] text-slate-500 font-montserrat">{{ new Date(event.created_at).toLocaleString() }}</p>
            <p v-if="event.reason" class="text-slate-700 font-montserrat whitespace-pre-wrap break-words">{{ event.reason }}</p>
            <a
              v-if="eventDocumentId(event)"
              :href="documentUrl(eventDocumentId(event))"
              target="_blank"
              rel="noopener"
              class="inline-flex items-center gap-1.5 rounded-md bg-white px-2.5 py-1 text-[11px] font-semibold text-brand-navy border border-slate-200 hover:border-brand-blue hover:text-brand-blue transition-colors"
            >
              <FileText class="size-3.5" />
              <span>View PDF</span>
              <ExternalLink class="size-3 opacity-60" />
            </a>
          </li>
        </ol>
      </div>
    </template>
  </section>
</template>
