<script setup lang="ts">
import { AlertCircle, FileText, Loader2, Lock, PenTool, ShieldCheck, Sparkles, UploadCloud } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import SignatureInput from '../ContractDetail/SignatureInput.vue'

withDefaults(defineProps<{
  signerName: string
  signerEmail?: string
  signerRole?: string
  signature: string | null
  signatureWidth: number
  includeNameBelowSignature?: boolean
  signingMethod?: 'e_signature' | 'scanned_upload'
  uploadedFile?: File | null
  canESign?: boolean
  consent: boolean
  hasPlacement: boolean
  submitting: boolean
  disabled: boolean
  attemptedSubmit: boolean
  error: string
}>(), {
  includeNameBelowSignature: false,
  signingMethod: 'e_signature',
  uploadedFile: null,
  canESign: true,
})

const emit = defineEmits<{
  'update:signerName': [value: string]
  'update:signature': [value: string | null]
  'update:signatureWidth': [value: number]
  'update:includeNameBelowSignature': [value: boolean]
  'update:signingMethod': [value: 'e_signature' | 'scanned_upload']
  'update:uploadedFile': [value: File | null]
  'update:consent': [value: boolean]
  submit: []
}>()

function onFileChange(event: Event) {
  const input = event.target as HTMLInputElement
  emit('update:uploadedFile', input.files?.[0] ?? null)
}

const sizePresets = [
  { label: 'Compact', value: 0.10 },
  { label: 'Small', value: 0.15 },
  { label: 'Standard', value: 0.20 },
  { label: 'Large', value: 0.28 },
]
</script>

<template>
  <div class="flex min-h-0 flex-col gap-4 rounded-2xl border border-slate-200 bg-white p-4 font-poppins shadow-sm">
    <!-- Header title + Method switcher -->
    <div class="shrink-0 border-b border-slate-100 pb-3 space-y-3">
      <div>
        <h3 class="text-base font-bold text-slate-800">Signer Credentials</h3>
        <p v-if="signerEmail || signerRole" class="mt-1 flex items-center gap-1.5 text-[11px] font-montserrat text-slate-500">
          <ShieldCheck class="size-3.5 shrink-0 text-emerald-600" />
          <span class="truncate">Verified session: {{ [signerEmail, signerRole].filter(Boolean).join(' · ') }}</span>
        </p>
      </div>

      <div class="grid grid-cols-2 gap-1 rounded-xl bg-slate-100 p-1 border border-slate-200/80" role="tablist" aria-label="Signing method">
        <button
          type="button"
          role="tab"
          :aria-selected="signingMethod === 'e_signature'"
          :disabled="submitting || !canESign"
          class="inline-flex items-center justify-center gap-1.5 rounded-lg px-2.5 py-1.5 text-xs font-semibold transition-all disabled:opacity-50"
          :class="signingMethod === 'e_signature' ? 'bg-white text-brand-navy shadow-xs' : 'text-slate-500 hover:text-slate-800'"
          @click="$emit('update:signingMethod', 'e_signature')"
        >
          <PenTool class="size-3.5" />
          Sign in App
        </button>
        <button
          type="button"
          role="tab"
          :aria-selected="signingMethod === 'scanned_upload'"
          :disabled="submitting"
          class="inline-flex items-center justify-center gap-1.5 rounded-lg px-2.5 py-1.5 text-xs font-semibold transition-all disabled:opacity-50"
          :class="signingMethod === 'scanned_upload' ? 'bg-white text-brand-navy shadow-xs' : 'text-slate-500 hover:text-slate-800'"
          @click="$emit('update:signingMethod', 'scanned_upload')"
        >
          <UploadCloud class="size-3.5" />
          Upload Signed PDF
        </button>
      </div>
    </div>

    <div class="min-h-0 space-y-4 lg:-mx-2 lg:overflow-y-auto lg:px-2">
      <!-- Upload Signed PDF Mode -->
      <template v-if="signingMethod === 'scanned_upload'">
        <div class="space-y-2">
          <label class="block text-xs font-semibold text-slate-700">
            Signed PDF Document <span class="text-red-500">*</span>
          </label>
          <label
            class="flex flex-col items-center justify-center gap-2 rounded-xl border-2 border-dashed p-6 text-center cursor-pointer transition-colors"
            :class="attemptedSubmit && !uploadedFile
              ? 'border-red-300 bg-red-50/40'
              : 'border-slate-300 bg-slate-50/60 hover:border-brand-blue hover:bg-brand-blue/5'"
          >
            <UploadCloud class="size-7 text-brand-blue" />
            <span class="text-xs font-semibold text-slate-700">
              {{ uploadedFile ? uploadedFile.name : 'Click to choose a signed PDF' }}
            </span>
            <span class="text-[11px] font-montserrat text-slate-500">
              PDF only · Maximum 10 MB · Preview updates automatically on the right
            </span>
            <input
              type="file"
              accept="application/pdf,.pdf"
              :disabled="submitting"
              class="sr-only"
              @change="onFileChange"
            />
          </label>
          <div
            v-if="uploadedFile"
            class="flex items-center justify-between gap-2 rounded-lg border border-emerald-200 bg-emerald-50/70 px-3 py-2 text-xs text-emerald-800"
          >
            <span class="flex items-center gap-2 min-w-0">
              <FileText class="size-4 shrink-0" />
              <span class="truncate font-medium">{{ uploadedFile.name }}</span>
            </span>
            <button
              type="button"
              class="text-[11px] font-semibold text-slate-600 hover:text-red-600 shrink-0"
              @click="$emit('update:uploadedFile', null)"
            >
              Remove
            </button>
          </div>
          <p v-if="attemptedSubmit && !uploadedFile" class="text-xs text-red-600 flex items-center gap-1">
            <AlertCircle class="w-3.5 h-3.5" /> Please attach a signed PDF document.
          </p>
        </div>
      </template>

      <!-- In-App E-Signature Mode -->
      <template v-else>
      <!-- Signer Full Name (Locked to Authenticated User) -->
      <div class="space-y-1.5">
        <div class="flex items-center justify-between gap-2">
          <label class="block text-xs font-semibold text-slate-700">
            Full Legal Name <span class="text-red-500">*</span>
          </label>
          <span class="inline-flex items-center gap-1 text-[10px] font-medium text-slate-500">
            <Lock class="size-3 text-slate-400" />
            Verified Account
          </span>
        </div>
        <input
          :value="signerName"
          type="text"
          maxlength="160"
          placeholder="Account profile name unavailable"
          disabled
          readonly
          aria-readonly="true"
          class="block w-full rounded-lg border bg-slate-50 px-3 py-2 text-sm text-slate-600 cursor-not-allowed select-none"
          :class="attemptedSubmit && !signerName.trim() ? 'border-red-400 ring-1 ring-red-200' : 'border-slate-200'"
        />
        <p v-if="attemptedSubmit && !signerName.trim()" class="text-xs text-red-600 flex items-center gap-1">
          <AlertCircle class="w-3.5 h-3.5" /> Full name is required.
        </p>
        <p v-else class="text-[11px] font-montserrat text-slate-500">
          Automatically populated from your authenticated profile to prevent impersonation.
        </p>
      </div>

      <!-- Optional Signature-Over-Name Toggle -->
      <div class="flex items-center justify-between gap-3 rounded-xl border border-slate-200/80 bg-slate-50/70 px-3 py-2.5">
        <div class="min-w-0">
          <p class="text-xs font-semibold text-slate-800">Add name below signature?</p>
          <p class="text-[11px] font-montserrat text-slate-500">
            Optional: prints your verified name centered under the signature and scales with it.
          </p>
        </div>
        <button
          type="button"
          role="switch"
          data-testid="toggle-name-below-signature"
          :aria-checked="includeNameBelowSignature"
          :disabled="disabled || submitting"
          class="relative inline-flex h-6 w-11 shrink-0 cursor-pointer items-center rounded-full border-2 border-transparent transition-colors focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-brand-blue/40 disabled:cursor-not-allowed disabled:opacity-50"
          :class="includeNameBelowSignature ? 'bg-brand-navy' : 'bg-slate-300'"
          @click="$emit('update:includeNameBelowSignature', !includeNameBelowSignature)"
        >
          <span
            class="pointer-events-none inline-block size-5 rounded-full bg-white shadow-sm transition-transform"
            :class="includeNameBelowSignature ? 'translate-x-5' : 'translate-x-0'"
          />
        </button>
      </div>

      <!-- Signature Pad / Upload -->
      <div class="space-y-1.5">
        <SignatureInput
          :disabled="disabled || submitting"
          :invalid="attemptedSubmit && !signature"
          required
          compact
          @change="$emit('update:signature', $event)"
        />
        <p v-if="attemptedSubmit && !signature" class="text-xs text-red-600 flex items-center gap-1">
          <AlertCircle class="w-3.5 h-3.5" /> Please draw or upload a signature.
        </p>
      </div>

      <!-- Signature Size Controls -->
      <div v-if="signature" class="space-y-2 rounded-xl border border-slate-100 bg-slate-50/80 p-2">
        <div class="flex items-center justify-between text-xs">
          <span class="font-semibold text-slate-700 flex items-center gap-1.5">
            <Sparkles class="size-3.5 text-brand-blue" /> Signature Size
          </span>
          <span class="font-mono text-brand-navy font-bold">{{ Math.round(signatureWidth * 100) }}% width</span>
        </div>
        <!-- Preset pills -->
        <div class="grid grid-cols-4 gap-1.5">
          <button
            v-for="preset in sizePresets"
            :key="preset.value"
            type="button"
            :disabled="disabled || submitting"
            class="py-1 px-2 text-[11px] font-semibold rounded-lg border transition-all"
            :class="Math.abs(signatureWidth - preset.value) < 0.02 ? 'bg-brand-navy text-white border-brand-navy shadow-xs' : 'bg-white text-slate-600 border-slate-200 hover:bg-slate-100'"
            @click="$emit('update:signatureWidth', preset.value)"
          >
            {{ preset.label }}
          </button>
        </div>
        <!-- Range slider -->
        <input
          type="range"
          min="0.08"
          max="0.35"
          step="0.01"
          :value="signatureWidth"
          :disabled="disabled || submitting"
          aria-label="Signature size"
          class="block w-full cursor-pointer accent-brand-navy"
          @input="$emit('update:signatureWidth', Number(($event.target as HTMLInputElement).value))"
        />
      </div>

      <div v-if="!signature && !hasPlacement" class="flex items-start gap-2 rounded-xl border p-2" :class="attemptedSubmit ? 'border-red-200 bg-red-50/50 text-red-800' : 'border-amber-200 bg-amber-50/50 text-amber-800'">
        <AlertCircle class="size-4 shrink-0 mt-0.5" />
        <div class="text-xs">
          <span class="block font-semibold">Placement Required <span class="text-red-500">*</span></span>
          <span class="text-[11px] opacity-80">Add a signature, then click the PDF to place it.</span>
        </div>
      </div>
      </template>
    </div>

    <div class="mt-auto shrink-0 space-y-2 border-t border-slate-100 pt-2">
      <!-- Intent Consent Checkbox (In-App E-Signature) -->
      <div v-if="signingMethod === 'e_signature'" class="space-y-1">
        <label class="flex items-start gap-2.5 text-xs text-slate-700 cursor-pointer">
          <input
            type="checkbox"
            :checked="consent"
            :disabled="disabled || submitting"
            class="mt-0.5 size-4 accent-brand-navy rounded cursor-pointer"
            @change="$emit('update:consent', ($event.target as HTMLInputElement).checked)"
          />
          <span>
            I confirm my intent to sign this approved draft at the position shown. <span class="text-red-500">*</span>
            <span class="mt-0.5 block font-montserrat text-[11px] text-slate-500">
              Legally binding under RA 8792 (Philippine E-Commerce Act). Once signed, this contract is sealed with SHA-256/HMAC-SHA256 and locked against direct edits.
            </span>
          </span>
        </label>
        <p v-if="attemptedSubmit && !consent" class="text-xs text-red-600 flex items-center gap-1 pl-6">
          <AlertCircle class="w-3.5 h-3.5" /> Consent confirmation is required.
        </p>
      </div>

      <!-- Error Banner -->
      <div v-if="error" class="rounded-xl border border-red-200 bg-red-50 p-3 text-xs text-red-700 flex items-start gap-2">
        <AlertCircle class="size-4 shrink-0 mt-0.5" />
        <span>{{ error }}</span>
      </div>

      <!-- Action Buttons -->
      <div class="flex justify-end">
        <Button
          type="button"
          :disabled="submitting || disabled"
          class="bg-brand-navy hover:bg-brand-dark text-white font-semibold flex items-center gap-2"
          @click="$emit('submit')"
        >
          <Loader2 v-if="submitting" class="size-4 animate-spin" />
          Submit Signed PDF
        </Button>
      </div>
    </div>
  </div>
</template>

