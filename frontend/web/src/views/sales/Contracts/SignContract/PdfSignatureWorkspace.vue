<script setup lang="ts">
import { computed, nextTick, onMounted, onUnmounted, ref, watch } from 'vue'
import VuePdfEmbed from '@/lib/pdfViewer'
import { ChevronLeft, ChevronRight, ZoomIn, ZoomOut, AlertCircle, CheckCircle2 } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { SIGNATURE_MIN_WIDTH, SIGNATURE_MAX_WIDTH, type SignaturePlacement } from '../ContractDetail/signDraftPdf'

const props = withDefaults(defineProps<{
  pdfSource: string
  signature: string | null
  signatureWidth: number
  signerName?: string
  includeNameBelowSignature?: boolean
  readonlyPreview?: boolean
  placement: SignaturePlacement | null
  disabled: boolean
  attemptedSubmit: boolean
}>(), {
  signerName: '',
  includeNameBelowSignature: false,
  readonlyPreview: false,
})

const emit = defineEmits<{
  'update:placement': [placement: SignaturePlacement | null]
  'update:signatureWidth': [width: number]
}>()

const page = ref(1)
const pageCount = ref(0)
const frame = ref<HTMLElement | null>(null)
const overlay = ref<HTMLButtonElement | null>(null)
const ready = ref(false)
const failure = ref(false)
const zoom = ref(100)

const position = ref({ x: 0.60, y: 0.70 })
const frameWidthPx = ref(600)
let frameObserver: ResizeObserver | null = null
let drag: { pointerId: number; x: number; y: number } | null = null
let resizing: { pointerId: number; startX: number; startWidth: number } | null = null

const previewNameFontPx = computed(() => {
  const boxPx = Math.max(24, frameWidthPx.value * props.signatureWidth)
  const chars = Math.max(1, (props.signerName || '').trim().length)
  const widthFit = (boxPx * 0.92) / (chars * 0.58)
  const propSize = boxPx * 0.095
  return Math.max(4, Math.min(13, propSize, widthFit))
})

function syncFrameWidth() {
  const rect = frame.value?.getBoundingClientRect()
  if (rect && rect.width > 0) {
    frameWidthPx.value = rect.width
  }
}

onMounted(() => {
  syncFrameWidth()
  if (typeof ResizeObserver !== 'undefined' && frame.value) {
    frameObserver = new ResizeObserver(syncFrameWidth)
    frameObserver.observe(frame.value)
  }
})

onUnmounted(() => {
  frameObserver?.disconnect()
  frameObserver = null
})

watch(page, () => { ready.value = false })
watch(() => props.pdfSource, () => {
  page.value = 1
  ready.value = false
  failure.value = false
})
watch(() => props.includeNameBelowSignature, async () => {
  if (!props.placement || props.readonlyPreview) return
  await nextTick()
  clampAndEmit(position.value.x, position.value.y, props.signatureWidth)
})
watch(zoom, () => { nextTick(syncFrameWidth) })

function clampAndEmit(x: number, y: number, width: number) {
  if (!frame.value || !ready.value || props.disabled) return
  const bounds = frame.value.getBoundingClientRect()
  const sigRect = overlay.value?.getBoundingClientRect()
  const heightRatio = sigRect && bounds.height > 0 && sigRect.height > 0 ? sigRect.height / bounds.height : 0.08

  const clampedX = Math.max(0, Math.min(x, 1 - width))
  const clampedY = Math.max(0, Math.min(y, 1 - heightRatio))
  position.value = { x: clampedX, y: clampedY }
  emit('update:placement', { page: page.value, x: clampedX, y: clampedY, width })
}

function placeAtPointer(event: MouseEvent) {
  if (props.readonlyPreview || !props.signature || !frame.value || props.disabled) return
  const bounds = frame.value.getBoundingClientRect()
  const sigWidth = bounds.width * props.signatureWidth
  const targetX = bounds.width > 0 ? (event.clientX - bounds.left - sigWidth / 2) / bounds.width : position.value.x
  const targetY = bounds.height > 0 ? (event.clientY - bounds.top - 20) / bounds.height : position.value.y
  clampAndEmit(targetX, targetY, props.signatureWidth)
}

function placeOnCurrentPage() {
  clampAndEmit(position.value.x, position.value.y, props.signatureWidth)
}

function dragStart(event: PointerEvent) {
  if (!overlay.value || props.disabled) return
  const bounds = overlay.value.getBoundingClientRect()
  overlay.value.setPointerCapture(event.pointerId)
  drag = { pointerId: event.pointerId, x: event.clientX - bounds.left, y: event.clientY - bounds.top }
}

function onPointerMove(event: PointerEvent) {
  if (!frame.value) return
  const bounds = frame.value.getBoundingClientRect()
  if (drag && drag.pointerId === event.pointerId) {
    const nx = (event.clientX - bounds.left - drag.x) / bounds.width
    const ny = (event.clientY - bounds.top - drag.y) / bounds.height
    clampAndEmit(nx, ny, props.signatureWidth)
  } else if (resizing && resizing.pointerId === event.pointerId) {
    const deltaX = (event.clientX - resizing.startX) / bounds.width
    const nextWidth = Math.max(SIGNATURE_MIN_WIDTH, Math.min(SIGNATURE_MAX_WIDTH, resizing.startWidth + deltaX))
    emit('update:signatureWidth', Number(nextWidth.toFixed(3)))
    clampAndEmit(position.value.x, position.value.y, nextWidth)
  }
}

function startResize(event: PointerEvent) {
  event.stopPropagation()
  if (props.disabled) return
  (event.target as HTMLElement).setPointerCapture(event.pointerId)
  resizing = { pointerId: event.pointerId, startX: event.clientX, startWidth: props.signatureWidth }
}
</script>

<template>
  <div class="flex min-h-0 flex-col gap-4 rounded-2xl border border-slate-200 bg-white p-4 shadow-sm">
    <!-- Top toolbar: Page switcher, zoom, placement indicator -->
    <div class="flex shrink-0 flex-wrap items-center justify-between gap-2 border-b border-slate-100 pb-2">
      <div class="flex items-center gap-2">
        <Button type="button" variant="outline" size="sm" data-testid="prev-page-btn" :disabled="disabled || page <= 1" @click="page--">
          <ChevronLeft class="size-4" />
        </Button>
        <span class="text-xs font-semibold text-slate-700 min-w-24 text-center">
          Page {{ page }} of {{ pageCount || '…' }}
        </span>
        <Button type="button" variant="outline" size="sm" data-testid="next-page-btn" :disabled="disabled || page >= pageCount" @click="page++">
          <ChevronRight class="size-4" />
        </Button>
      </div>

      <!-- Placement badge -->
      <div class="flex items-center gap-2">
        <template v-if="!readonlyPreview">
          <button
            v-if="signature && (!placement || placement.page !== page) && ready"
            type="button"
            data-testid="place-on-current-page-btn"
            :disabled="disabled"
            class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold bg-brand-navy text-white hover:bg-brand-dark transition-colors cursor-pointer"
            @click="placeOnCurrentPage"
          >
            {{ placement ? `Move here (Page ${page})` : `Place on Page ${page}` }}
          </button>
          <span v-if="placement" class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
            <CheckCircle2 class="size-3.5" /> Placed on Page {{ placement.page }}
          </span>
          <span v-else class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-medium" :class="attemptedSubmit ? 'bg-red-50 text-red-700 border border-red-200' : 'bg-slate-100 text-slate-600'">
            <AlertCircle class="size-3.5" /> Click document to place
          </span>
        </template>
        <span v-else class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold bg-blue-50 text-brand-navy border border-blue-200">
          Uploaded PDF Preview
        </span>

        <!-- Zoom controls -->
        <div class="flex items-center gap-1 border-l border-slate-200 pl-2">
          <Button type="button" variant="ghost" size="sm" :disabled="zoom <= 75" @click="zoom = Math.max(75, zoom - 15)">
            <ZoomOut class="size-3.5" />
          </Button>
          <span class="text-[11px] text-slate-500 font-mono w-10 text-center">{{ zoom }}%</span>
          <Button type="button" variant="ghost" size="sm" :disabled="zoom >= 150" @click="zoom = Math.min(150, zoom + 15)">
            <ZoomIn class="size-3.5" />
          </Button>
        </div>
      </div>
    </div>

    <!-- PDF Canvas Viewport -->
    <div class="relative min-h-0 max-h-[68dvh] overflow-auto rounded-xl border border-slate-200 bg-slate-100/80 p-2 sm:p-4 lg:max-h-none lg:flex-1">
      <div v-if="!ready && !failure" class="h-96 flex flex-col items-center justify-center gap-2 text-slate-400">
        <div class="size-8 rounded-full border-2 border-brand-navy border-t-transparent animate-spin" />
        <span class="text-xs">Rendering contract PDF…</span>
      </div>

      <div
        ref="frame"
        class="relative mx-auto transition-transform origin-top select-none shadow-md"
        :style="{ width: `${zoom}%`, maxWidth: '100%' }"
        @click="placeAtPointer"
      >
        <VuePdfEmbed
          :source="pdfSource"
          :page="page"
          @loaded="pageCount = $event.numPages"
          @rendered="ready = true; syncFrameWidth()"
          @loading-failed="failure = true"
          @rendering-failed="failure = true"
        />

        <!-- Placed Signature Box (Interactive & travels across all pages) -->
        <button
          v-if="!readonlyPreview && ready && signature"
          ref="overlay"
          type="button"
          data-testid="signature-overlay-box"
          :disabled="disabled"
          class="absolute touch-none cursor-move rounded border-2 shadow-lg group focus-visible:outline-2 focus-visible:outline-brand-navy min-w-0"
          :class="placement && placement.page !== page
            ? 'border-dashed border-brand-blue/80 bg-brand-blue/10 opacity-85 hover:opacity-100'
            : 'border-brand-blue bg-brand-blue/15'"
          :style="{
            left: `${position.x * 100}%`,
            top: `${position.y * 100}%`,
            width: `${signatureWidth * 100}%`
          }"
          @click.stop="placeOnCurrentPage"
          @pointerdown="dragStart"
          @pointermove="onPointerMove"
          @lostpointercapture="drag = null"
          @keydown.left.prevent="clampAndEmit(position.x - 0.01, position.y, signatureWidth)"
          @keydown.right.prevent="clampAndEmit(position.x + 0.01, position.y, signatureWidth)"
          @keydown.up.prevent="clampAndEmit(position.x, position.y - 0.01, signatureWidth)"
          @keydown.down.prevent="clampAndEmit(position.x, position.y + 0.01, signatureWidth)"
        >
          <img :src="signature" alt="Signature preview" draggable="false" class="block w-full select-none p-0.5" />
          <div
            v-if="includeNameBelowSignature && signerName.trim()"
            data-testid="signature-name-preview"
            class="w-full px-0.5 pb-0.5 text-center overflow-hidden"
          >
            <div class="w-full border-t border-slate-800/80 mb-0.5" />
            <p
              class="font-bold text-slate-900 leading-tight truncate select-none"
              :style="{ fontSize: `${previewNameFontPx.toFixed(1)}px` }"
            >
              {{ signerName.trim() }}
            </p>
          </div>
          <span class="absolute -top-5 left-0 px-1.5 py-0.5 bg-brand-navy text-[10px] text-white font-mono rounded opacity-90 whitespace-nowrap">
            {{ placement && placement.page !== page ? `Click/drag to move to p.${page}` : `${Math.round(signatureWidth * 100)}% size` }}
          </span>
          <!-- Corner Resize Handle (Bottom-Right) -->
          <span
            class="absolute -bottom-1.5 -right-1.5 size-3.5 bg-brand-navy rounded-sm border-2 border-white cursor-se-resize shadow touch-none"
            title="Drag to resize signature"
            @pointerdown="startResize"
            @pointermove="onPointerMove"
            @lostpointercapture="resizing = null"
          />
        </button>
      </div>
    </div>
  </div>
</template>

