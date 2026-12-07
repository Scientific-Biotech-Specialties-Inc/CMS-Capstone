<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { ShieldCheck, ShieldAlert, ShieldQuestion, Lock, Copy, Check, FileCheck2 } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useAuth } from '@/composables/useAuth'

interface SignatureEvidence {
  actor_id?: number
  signer_name?: string | null
  signer_email?: string | null
  signer_role?: string | null
  signed_at?: string | null
  sha256?: string | null
  draft_document_id?: string | null
  draft_sha256?: string | null
  consent_accepted?: boolean
  consent_text?: string | null
  legal_basis?: string | null
  ip_address?: string | null
  user_agent?: string | null
}

interface VerificationPayload {
  document_id: string
  status: 'verified' | 'tampered' | 'unsealed' | 'missing'
  verified: boolean
  legal_binding: boolean
  doc_category: string
  content_sha256: string | null
  computed_sha256: string | null
  digital_signature: string | null
  signature_algorithm: string | null
  issuer: string | null
  signed_at: string | null
  signed_by: number | string | null
  signed_by_name: string | null
  signed_by_email: string | null
  signed_by_role: string | null
  signature_evidence: SignatureEvidence | null
}

const props = withDefaults(defineProps<{
  documentId: string | null | undefined
  variant?: 'pill' | 'banner'
}>(), { variant: 'pill' })

const { state: authState } = useAuth()
const apiBase = import.meta.env.VITE_CONTRACT_API_URL as string

const loading = ref(false)
const verification = ref<VerificationPayload | null>(null)
const showModal = ref(false)
const copiedField = ref<string | null>(null)

async function verifyDocument() {
  const sessionId = typeof localStorage !== 'undefined' ? localStorage.getItem('session_id') : null
  if (!props.documentId || (!authState.token && !sessionId)) {
    verification.value = null
    return
  }
  loading.value = true
  try {
    const headers: Record<string, string> = {
      Accept: 'application/json',
    }
    if (authState.token) headers.Authorization = `Bearer ${authState.token}`
    if (sessionId) headers['X-Session-ID'] = sessionId

    const res = await fetch(`${apiBase}/documents/${encodeURIComponent(props.documentId)}/verify`, {
      headers,
      credentials: 'same-origin',
    })
    if (res.ok) {
      const json = await res.json()
      verification.value = json.data ?? null
    } else {
      verification.value = null
    }
  } catch {
    verification.value = null
  } finally {
    loading.value = false
  }
}

onMounted(verifyDocument)
watch(() => props.documentId, verifyDocument)

const shortHash = computed(() => {
  const hash = verification.value?.content_sha256 || verification.value?.computed_sha256
  if (!hash) return ''
  return `${hash.slice(0, 8)}…${hash.slice(-6)}`
})

const formattedSignedAt = computed(() => {
  const raw = verification.value?.signed_at
  if (!raw) return ''
  const dt = new Date(raw)
  return Number.isNaN(dt.getTime()) ? raw : dt.toLocaleString()
})

const pillLabel = computed(() => {
  const v = verification.value
  if (!v) return ''
  if (v.status === 'verified') {
    return v.legal_binding ? 'Legally Binding · Verified' : 'Digitally Signed · Verified'
  }
  if (v.status === 'tampered') return 'Integrity Alert'
  if (v.status === 'missing') return 'File Unavailable'
  return 'Legacy · Unsealed'
})

const pillClass = computed(() => {
  const v = verification.value
  if (!v) return ''
  if (v.status === 'verified') return 'bg-emerald-50 text-emerald-700 border-emerald-200 hover:bg-emerald-100'
  if (v.status === 'tampered') return 'bg-red-50 text-red-700 border-red-200 hover:bg-red-100'
  return 'bg-amber-50 text-amber-800 border-amber-200 hover:bg-amber-100'
})

async function copyValue(key: string, value?: string | null) {
  if (!value || typeof navigator === 'undefined' || !navigator.clipboard) return
  try {
    await navigator.clipboard.writeText(value)
    copiedField.value = key
    setTimeout(() => {
      if (copiedField.value === key) copiedField.value = null
    }, 1800)
  } catch {
    // ignore clipboard failures in restricted contexts
  }
}
</script>

<template>
  <template v-if="documentId">
    <!-- Loading Skeleton -->
    <div
      v-if="loading"
      :class="variant === 'banner' ? 'h-16 w-full rounded-xl bg-slate-100 animate-pulse' : 'h-7 w-36 rounded-full bg-slate-100 animate-pulse'"
      role="status"
      aria-label="Verifying document integrity"
    />

    <!-- Compact Pill Variant (for DocumentViewer header) -->
    <button
      v-else-if="verification && variant === 'pill'"
      type="button"
      @click="showModal = true"
      class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-xs font-semibold font-poppins transition-colors"
      :class="pillClass"
      title="View cryptographic integrity & digital signature proof"
    >
      <ShieldCheck v-if="verification.status === 'verified'" class="size-3.5 shrink-0" />
      <ShieldAlert v-else-if="verification.status === 'tampered'" class="size-3.5 shrink-0" />
      <ShieldQuestion v-else class="size-3.5 shrink-0" />
      <span>{{ pillLabel }}</span>
    </button>

    <!-- Full Banner Variant (for Signed Contract Detail page) -->
    <div
      v-else-if="verification && variant === 'banner'"
      role="status"
      class="rounded-xl border p-4 flex flex-wrap items-center justify-between gap-4 font-poppins"
      :class="verification.status === 'verified'
        ? 'border-emerald-200 bg-emerald-50/70 text-emerald-900'
        : verification.status === 'tampered'
          ? 'border-red-200 bg-red-50 text-red-900'
          : 'border-amber-200 bg-amber-50 text-amber-900'"
    >
      <div class="flex items-start gap-3 min-w-0">
        <span
          class="inline-flex size-10 shrink-0 items-center justify-center rounded-lg border bg-white"
          :class="verification.status === 'verified'
            ? 'border-emerald-200 text-emerald-600'
            : verification.status === 'tampered'
              ? 'border-red-200 text-red-600'
              : 'border-amber-200 text-amber-600'"
        >
          <ShieldCheck v-if="verification.status === 'verified'" class="size-5" />
          <ShieldAlert v-else-if="verification.status === 'tampered'" class="size-5" />
          <Lock v-else class="size-5" />
        </span>
        <div class="min-w-0">
          <div class="flex flex-wrap items-center gap-2">
            <h2 class="text-sm font-bold">
              <template v-if="verification.status === 'verified'">Legally Binding · Integrity Verified</template>
              <template v-else-if="verification.status === 'tampered'">Integrity Alert · File Modified After Signing</template>
              <template v-else>Legally Binding · Locked</template>
            </h2>
            <span
              v-if="shortHash"
              class="rounded-md bg-white/80 px-2 py-0.5 font-mono text-[11px] border border-black/10"
            >
              SHA-256: {{ shortHash }}
            </span>
          </div>
          <p class="mt-1 text-xs font-montserrat opacity-85">
            <template v-if="verification.status === 'tampered'">
              The stored PDF no longer matches the cryptographic digest sealed at signing. Investigate immediately before relying on this file.
            </template>
            <template v-else>
              <span v-if="verification.signed_by_name">Signed by <strong>{{ verification.signed_by_name }}</strong></span>
              <span v-if="formattedSignedAt"> on {{ formattedSignedAt }}</span>
              <span> · Direct edits &amp; deletion are locked; use Create Amendment for any changes.</span>
            </template>
          </p>
        </div>
      </div>

      <Button
        type="button"
        variant="outline"
        size="sm"
        class="h-8 bg-white text-xs font-semibold border-black/15 text-brand-navy hover:border-brand-blue"
        @click="showModal = true"
      >
        <FileCheck2 class="size-3.5" />
        View Legal Proof
      </Button>
    </div>

    <!-- Legal Proof & Digital Signature Metadata Dialog -->
    <Dialog v-model:open="showModal">
      <DialogContent class="max-w-lg max-h-[85dvh] overflow-y-auto rounded-2xl p-6 font-poppins">
        <DialogHeader class="text-left border-b border-slate-100 pb-4">
          <div class="flex items-center gap-2.5">
            <span
              class="inline-flex size-10 shrink-0 items-center justify-center rounded-xl"
              :class="verification?.status === 'verified'
                ? 'bg-emerald-50 text-emerald-600'
                : verification?.status === 'tampered'
                  ? 'bg-red-50 text-red-600'
                  : 'bg-amber-50 text-amber-600'"
            >
              <ShieldCheck v-if="verification?.status === 'verified'" class="size-5" />
              <ShieldAlert v-else-if="verification?.status === 'tampered'" class="size-5" />
              <ShieldQuestion v-else class="size-5" />
            </span>
            <div>
              <DialogTitle class="text-base font-bold text-slate-800">
                Digital Signature &amp; Integrity Proof
              </DialogTitle>
              <DialogDescription class="text-xs font-montserrat text-slate-500 mt-0.5">
                Live cryptographic verification against stored file bytes.
              </DialogDescription>
            </div>
          </div>
        </DialogHeader>

        <div v-if="verification" class="mt-4 space-y-4 text-xs">
          <!-- Status Summary -->
          <div
            class="rounded-xl border p-3.5 flex items-center justify-between gap-2"
            :class="verification.status === 'verified'
              ? 'border-emerald-200 bg-emerald-50 text-emerald-800'
              : verification.status === 'tampered'
                ? 'border-red-200 bg-red-50 text-red-800'
                : 'border-amber-200 bg-amber-50 text-amber-900'"
          >
            <div>
              <p class="font-bold">{{ pillLabel }}</p>
              <p class="font-montserrat text-[11px] mt-0.5 opacity-85">
                <template v-if="verification.status === 'verified'">
                  File SHA-256 digest and HMAC-SHA256 seal match the original record.
                </template>
                <template v-else-if="verification.status === 'tampered'">
                  Mismatch detected between stored hash and current file on disk!
                </template>
                <template v-else>
                  This document was uploaded before cryptographic sealing was enabled.
                </template>
              </p>
            </div>
            <span class="shrink-0 rounded-full bg-white px-2.5 py-1 text-[11px] font-semibold border border-black/10">
              {{ verification.signature_algorithm || 'Unsealed' }}
            </span>
          </div>

          <!-- Signer & Provenance Details -->
          <dl class="divide-y divide-slate-100 rounded-xl border border-slate-200 bg-white">
            <div class="flex justify-between gap-4 px-4 py-2.5">
              <dt class="text-slate-500 font-medium">Issuer</dt>
              <dd class="font-semibold text-slate-800 text-right">{{ verification.issuer || 'SBSI Contract Management System' }}</dd>
            </div>
            <div v-if="verification.signed_by_name" class="flex justify-between gap-4 px-4 py-2.5">
              <dt class="text-slate-500 font-medium">Signed / Uploaded By</dt>
              <dd class="font-semibold text-slate-800 text-right">
                {{ verification.signed_by_name }}
                <span v-if="verification.signed_by_role" class="text-slate-500 font-normal">({{ verification.signed_by_role }})</span>
              </dd>
            </div>
            <div v-if="verification.signed_by_email" class="flex justify-between gap-4 px-4 py-2.5">
              <dt class="text-slate-500 font-medium">Verified Email</dt>
              <dd class="font-mono text-slate-700 text-right">{{ verification.signed_by_email }}</dd>
            </div>
            <div v-if="formattedSignedAt" class="flex justify-between gap-4 px-4 py-2.5">
              <dt class="text-slate-500 font-medium">Sealed Timestamp</dt>
              <dd class="font-mono text-slate-700 text-right">{{ formattedSignedAt }}</dd>
            </div>
            <div v-if="verification.signature_evidence?.legal_basis" class="flex justify-between gap-4 px-4 py-2.5">
              <dt class="text-slate-500 font-medium">Legal Basis</dt>
              <dd class="font-semibold text-brand-navy text-right">{{ verification.signature_evidence.legal_basis }}</dd>
            </div>
            <div v-if="verification.signature_evidence?.ip_address" class="flex justify-between gap-4 px-4 py-2.5">
              <dt class="text-slate-500 font-medium">Recorded IP</dt>
              <dd class="font-mono text-slate-700 text-right">{{ verification.signature_evidence.ip_address }}</dd>
            </div>
          </dl>

          <!-- Cryptographic Digests -->
          <div class="space-y-2.5">
            <div v-if="verification.content_sha256" class="rounded-lg border border-slate-200 bg-slate-50 p-3">
              <div class="flex items-center justify-between gap-2 mb-1">
                <span class="text-[11px] font-semibold text-slate-600">Document SHA-256 Fingerprint</span>
                <button
                  type="button"
                  class="inline-flex items-center gap-1 text-[11px] font-semibold text-brand-blue hover:text-brand-navy"
                  @click="copyValue('sha256', verification.content_sha256)"
                >
                  <Check v-if="copiedField === 'sha256'" class="size-3" />
                  <Copy v-else class="size-3" />
                  {{ copiedField === 'sha256' ? 'Copied' : 'Copy' }}
                </button>
              </div>
              <p class="font-mono text-[11px] text-slate-800 break-all">{{ verification.content_sha256 }}</p>
            </div>

            <div v-if="verification.digital_signature" class="rounded-lg border border-slate-200 bg-slate-50 p-3">
              <div class="flex items-center justify-between gap-2 mb-1">
                <span class="text-[11px] font-semibold text-slate-600">Digital Signature Seal ({{ verification.signature_algorithm }})</span>
                <button
                  type="button"
                  class="inline-flex items-center gap-1 text-[11px] font-semibold text-brand-blue hover:text-brand-navy"
                  @click="copyValue('sig', verification.digital_signature)"
                >
                  <Check v-if="copiedField === 'sig'" class="size-3" />
                  <Copy v-else class="size-3" />
                  {{ copiedField === 'sig' ? 'Copied' : 'Copy' }}
                </button>
              </div>
              <p class="font-mono text-[11px] text-slate-800 break-all">{{ verification.digital_signature }}</p>
            </div>

            <div v-if="verification.signature_evidence?.draft_sha256" class="rounded-lg border border-slate-200 bg-slate-50 p-3">
              <span class="block text-[11px] font-semibold text-slate-600 mb-1">Unsigned Approved Draft SHA-256</span>
              <p class="font-mono text-[11px] text-slate-700 break-all">{{ verification.signature_evidence.draft_sha256 }}</p>
            </div>
          </div>

          <div class="flex justify-end pt-2">
            <Button type="button" variant="outline" size="sm" @click="showModal = false">Close</Button>
          </div>
        </div>
      </DialogContent>
    </Dialog>
  </template>
</template>
