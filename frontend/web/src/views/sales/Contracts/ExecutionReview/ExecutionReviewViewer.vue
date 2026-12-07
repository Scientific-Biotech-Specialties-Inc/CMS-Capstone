<script setup lang="ts">
import { ref, watch } from 'vue'
import VuePdfEmbed from '@/lib/pdfViewer'
import { AlertCircle, ChevronLeft, ChevronRight, Download, RotateCcw, ZoomIn, ZoomOut } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'

const props = defineProps<{
  pdfUrl: string
  fileName: string
  loading: boolean
  loadError: string
}>()

defineEmits<{ retry: [] }>()

const page = ref(1)
const pageCount = ref(0)
const rendered = ref(false)
const renderFailed = ref(false)
const zoom = ref(100)

watch(() => props.pdfUrl, () => {
  page.value = 1
  pageCount.value = 0
  rendered.value = false
  renderFailed.value = false
})

watch(page, () => {
  rendered.value = false
})
</script>

<template>
  <section class="flex flex-1 min-h-0 flex-col rounded-2xl border border-slate-200 bg-white shadow-sm overflow-hidden font-poppins">
    <!-- Viewer Toolbar -->
    <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-100 bg-slate-50/70 px-4 py-2.5">
      <div class="flex items-center gap-2">
        <Button type="button" variant="outline" size="sm" :disabled="loading || page <= 1" @click="page--">
          <ChevronLeft class="size-4" />
        </Button>
        <span class="text-xs font-semibold text-slate-700 min-w-24 text-center tabular-nums">
          Page {{ page }} of {{ pageCount || '…' }}
        </span>
        <Button type="button" variant="outline" size="sm" :disabled="loading || !pageCount || page >= pageCount" @click="page++">
          <ChevronRight class="size-4" />
        </Button>
      </div>

      <div class="flex items-center gap-1.5">
        <Button type="button" variant="ghost" size="sm" :disabled="zoom <= 75" @click="zoom = Math.max(75, zoom - 15)">
          <ZoomOut class="size-4" />
        </Button>
        <span class="text-xs font-mono text-slate-600 w-11 text-center tabular-nums">{{ zoom }}%</span>
        <Button type="button" variant="ghost" size="sm" :disabled="zoom >= 160" @click="zoom = Math.min(160, zoom + 15)">
          <ZoomIn class="size-4" />
        </Button>
        <Button type="button" variant="ghost" size="sm" title="Reset zoom" @click="zoom = 100">
          <RotateCcw class="size-3.5" />
        </Button>

        <a
          v-if="pdfUrl"
          :href="pdfUrl"
          :download="fileName || 'contract-document.pdf'"
          class="ml-1 inline-flex h-8 items-center gap-1.5 rounded-lg border border-slate-200 bg-white px-3 text-xs font-semibold text-brand-navy hover:border-brand-blue transition-colors"
        >
          <Download class="size-3.5" />
          Download
        </a>
      </div>
    </div>

    <!-- Full-Page Canvas Area -->
    <div class="relative flex-1 min-h-[65dvh] overflow-auto bg-slate-100/90 p-4 sm:p-6">
      <!-- Skeleton Loader -->
      <div v-if="loading" class="mx-auto max-w-3xl space-y-4 rounded-xl bg-white p-8 shadow-sm animate-pulse">
        <div class="h-6 w-2/3 rounded bg-slate-200" />
        <div class="h-4 w-full rounded bg-slate-100" />
        <div class="h-4 w-5/6 rounded bg-slate-100" />
        <div class="h-[460px] w-full rounded-lg bg-slate-100" />
      </div>

      <!-- Error State -->
      <div v-else-if="loadError || renderFailed" class="mx-auto max-w-md rounded-2xl border border-red-200 bg-red-50 p-6 text-center space-y-3 mt-8">
        <AlertCircle class="size-8 text-red-500 mx-auto" />
        <h2 class="text-sm font-bold text-red-800">Could Not Display Document</h2>
        <p class="text-xs font-montserrat text-red-700">
          {{ loadError || 'The submitted PDF could not be rendered in the browser.' }}
        </p>
        <div class="flex items-center justify-center gap-2 pt-1">
          <Button type="button" variant="outline" size="sm" @click="$emit('retry')">Try Again</Button>
          <a
            v-if="pdfUrl"
            :href="pdfUrl"
            :download="fileName || 'contract-document.pdf'"
            class="inline-flex h-8 items-center gap-1.5 rounded-lg bg-brand-navy px-3 text-xs font-semibold text-white hover:bg-brand-dark"
          >
            <Download class="size-3.5" />
            Download PDF
          </a>
        </div>
      </div>

      <!-- PDF Document -->
      <div v-else-if="pdfUrl" class="mx-auto transition-all" :style="{ width: `${zoom}%`, maxWidth: '100%' }">
        <div v-if="!rendered" class="mx-auto max-w-3xl space-y-4 rounded-xl bg-white p-8 shadow-sm animate-pulse mb-4">
          <div class="h-5 w-1/2 rounded bg-slate-200" />
          <div class="h-[420px] w-full rounded-lg bg-slate-100" />
        </div>
        <div class="mx-auto max-w-4xl rounded-xl bg-white shadow-md overflow-hidden">
          <VuePdfEmbed
            :source="pdfUrl"
            :page="page"
            @loaded="pageCount = $event.numPages"
            @rendered="rendered = true"
            @loading-failed="renderFailed = true"
            @rendering-failed="renderFailed = true"
          />
        </div>
      </div>
    </div>
  </section>
</template>
