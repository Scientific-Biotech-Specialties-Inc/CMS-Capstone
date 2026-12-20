<script setup lang="ts">
import { computed } from 'vue'
import { ShieldAlert, Eye } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import type { AntiScreenshotReason } from '@/composables/useAntiScreenshot'

const props = defineProps<{
  isShieldActive: boolean
  shieldReason: AntiScreenshotReason
  signerName: string
  signerEmail?: string
  contractCode?: string
  timestamp: string
}>()

const emit = defineEmits<{
  resume: []
}>()

const watermarkLine = computed(() => {
  const parts = [
    'CONFIDENTIAL · DO NOT SCREENSHOT',
    props.signerName?.trim() || 'Authorized Signer',
    props.signerEmail?.trim() || '',
    props.contractCode?.trim() || '',
    props.timestamp,
  ].filter(Boolean)
  return parts.join(' · ')
})

const shieldTitle = computed(() => {
  if (props.shieldReason === 'shortcut' || props.shieldReason === 'print') {
    return 'Screen Capture & Printing Restricted'
  }
  return 'Signing Workspace Hidden for Security'
})

const shieldDescription = computed(() => {
  if (props.shieldReason === 'shortcut' || props.shieldReason === 'print') {
    return 'Screenshots, screen snipping, and printing are disabled during the e-signature process to protect document confidentiality.'
  }
  return 'The document and signature workspace are automatically hidden while this window is unfocused or a screen-capture overlay is active.'
})
</script>

<template>
  <!-- Diagonal Forensic Watermark Layer (scoped inside parent relative container) -->
  <div
    aria-hidden="true"
    data-testid="anti-screenshot-watermark"
    class="pointer-events-none fixed inset-0 z-30 overflow-hidden select-none print:hidden"
  >
    <div class="grid h-[140vh] w-[140vw] -translate-x-[20vw] -translate-y-[20vh] -rotate-24 grid-cols-2 content-around gap-y-24 opacity-[0.065]">
      <p
        v-for="idx in 12"
        :key="idx"
        class="whitespace-nowrap text-center font-poppins text-xs font-bold tracking-widest text-[#252578] uppercase"
      >
        {{ watermarkLine }}
      </p>
    </div>
  </div>

  <!-- Full-Screen Privacy Curtain on Blur / Shortcut / Print -->
  <div
    v-if="isShieldActive"
    role="alertdialog"
    aria-modal="true"
    aria-label="Screen capture restricted"
    data-testid="anti-screenshot-shield"
    class="fixed inset-0 z-[100] flex items-center justify-center bg-slate-950/95 p-6 backdrop-blur-xl font-poppins print:hidden"
  >
    <div class="w-full max-w-md rounded-2xl bg-white p-8 text-center shadow-2xl space-y-4">
      <div class="mx-auto flex h-14 w-14 items-center justify-center rounded-full bg-[#FEF2F2] text-[#EF4444]">
        <ShieldAlert class="h-7 w-7" />
      </div>
      <div class="space-y-2">
        <h2 class="text-lg font-bold text-[#1E293B]">{{ shieldTitle }}</h2>
        <p class="text-xs font-montserrat leading-relaxed text-slate-600">
          {{ shieldDescription }}
        </p>
      </div>
      <div class="pt-2">
        <Button
          type="button"
          data-testid="resume-signing-btn"
          class="h-10 px-6 text-sm font-semibold bg-[#252578] hover:bg-[#2F2F8E] text-white inline-flex items-center gap-2"
          @click="emit('resume')"
        >
          <Eye class="w-4 h-4" />
          Resume Signing
        </Button>
      </div>
    </div>
  </div>

  <!-- Print-only fallback notice -->
  <div class="anti-screenshot-print-notice hidden print:flex flex-col items-center justify-center p-12 text-center font-poppins">
    <h2 class="text-xl font-bold text-[#1E293B]">Printing &amp; Screen Capture Disabled</h2>
    <p class="mt-2 text-sm font-montserrat text-slate-600">
      This e-signature session is protected. Unauthorized printing or screen capture is not permitted.
    </p>
  </div>
</template>

<style>
@media print {
  .anti-screenshot-protected {
    display: none !important;
    visibility: hidden !important;
  }

  .anti-screenshot-print-notice {
    display: flex !important;
  }
}
</style>
