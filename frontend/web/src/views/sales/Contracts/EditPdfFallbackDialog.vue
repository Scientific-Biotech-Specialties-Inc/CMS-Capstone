<script setup lang="ts">
import { ref } from 'vue'
import { Sparkles, UploadCloud, X, Loader2, AlertCircle } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { useDocumentUpload } from '@/composables/useDocumentUpload'
import type { UploadedDoc } from '@/types/contract'

const props = defineProps<{
  open: boolean
  documentName: string
  replacesDocumentId: string
}>()

const emit = defineEmits<{
  'update:open': [value: boolean]
  regenerate: []
  uploaded: [doc: UploadedDoc]
}>()

const { detectType, validate, uploadFile } = useDocumentUpload()
const fileInput = ref<HTMLInputElement | null>(null)
const uploading = ref(false)
const uploadError = ref('')

function close() {
  if (uploading.value) return
  uploadError.value = ''
  emit('update:open', false)
}

async function onFileChange(e: Event) {
  const file = (e.target as HTMLInputElement).files?.[0]
  if (fileInput.value) fileInput.value.value = ''
  if (!file) return

  const err = validate(file, [])
  if (err) {
    uploadError.value = err
    return
  }

  uploadError.value = ''
  uploading.value = true

  const type = detectType(file)!
  const newDoc: UploadedDoc = {
    file,
    name: file.name,
    size: file.size,
    type,
    previewUrl: type === 'pdf' ? URL.createObjectURL(file) : '',
    uploadStatus: 'uploading',
    replacesDocumentId: props.replacesDocumentId,
    replacesDocumentName: props.documentName,
  }

  try {
    await uploadFile(
      newDoc,
      (patch) => Object.assign(newDoc, patch),
      { replacesDocumentId: props.replacesDocumentId },
    )
    if (newDoc.uploadStatus === 'error' || !newDoc.id) {
      uploadError.value = newDoc.errorMessage || 'Failed to upload replacement document.'
      return
    }
    emit('uploaded', newDoc)
    emit('update:open', false)
  } finally {
    uploading.value = false
  }
}
</script>

<template>
  <Teleport to="body">
    <div
      v-if="open"
      class="fixed inset-0 z-50 flex items-center justify-center bg-black/45 p-4 font-poppins"
      @click.self="close"
    >
      <div class="w-full max-w-lg rounded-xl border border-black/10 bg-white shadow-xl overflow-hidden">
        <!-- Header -->
        <div class="flex items-start justify-between gap-4 border-b border-black/8 px-6 py-4">
          <div>
            <h2 class="text-base font-semibold text-slate-900">Edit Unsigned PDF</h2>
            <p class="mt-0.5 text-xs text-slate-500 font-montserrat">
              <strong class="text-slate-700">{{ documentName }}</strong> was uploaded as an external PDF and does not have editable source text saved.
            </p>
          </div>
          <button
            type="button"
            @click="close"
            :disabled="uploading"
            class="flex h-8 w-8 items-center justify-center rounded-lg text-slate-400 hover:bg-slate-100 hover:text-slate-700 transition disabled:opacity-40"
          >
            <X class="w-4 h-4" />
          </button>
        </div>

        <!-- Options -->
        <div class="space-y-3 p-6">
          <button
            type="button"
            :disabled="uploading"
            @click="emit('regenerate')"
            class="group flex w-full items-start gap-4 rounded-xl border border-black/10 bg-white p-4 text-left transition hover:border-[#2E85D8] hover:bg-[#2E85D8]/[0.03] disabled:opacity-50 cursor-pointer"
          >
            <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-[#252578]/10 text-[#252578] group-hover:bg-[#252578] group-hover:text-white transition-colors">
              <Sparkles class="w-5 h-5" />
            </div>
            <div class="flex-1">
              <p class="text-sm font-semibold text-slate-900">Regenerate Revised Draft in Editor</p>
              <p class="mt-0.5 text-xs text-slate-500 font-montserrat">
                Open the in-app Contract Editor pre-filled with your current amendment details so you can edit and save a revised PDF.
              </p>
            </div>
          </button>

          <button
            type="button"
            :disabled="uploading"
            @click="fileInput?.click()"
            class="group flex w-full items-start gap-4 rounded-xl border border-black/10 bg-white p-4 text-left transition hover:border-[#2E85D8] hover:bg-[#2E85D8]/[0.03] disabled:opacity-50 cursor-pointer"
          >
            <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-[#2E85D8]/10 text-[#2E85D8] group-hover:bg-[#2E85D8] group-hover:text-white transition-colors">
              <Loader2 v-if="uploading" class="w-5 h-5 animate-spin" />
              <UploadCloud v-else class="w-5 h-5" />
            </div>
            <div class="flex-1">
              <p class="text-sm font-semibold text-slate-900">
                {{ uploading ? 'Uploading Replacement File...' : 'Upload Replacement File' }}
              </p>
              <p class="mt-0.5 text-xs text-slate-500 font-montserrat">
                Upload an edited PDF or DOCX from your computer. It will replace this unsigned draft once the amendment is approved.
              </p>
            </div>
          </button>

          <input
            ref="fileInput"
            type="file"
            accept=".pdf,.docx,application/pdf,application/vnd.openxmlformats-officedocument.wordprocessingml.document"
            class="hidden"
            @change="onFileChange"
          />

          <div
            v-if="uploadError"
            class="flex items-start gap-2 rounded-lg border border-red-200 bg-red-50 px-3.5 py-2.5 text-xs text-red-600"
          >
            <AlertCircle class="w-4 h-4 shrink-0 mt-0.5" />
            <span>{{ uploadError }}</span>
          </div>
        </div>

        <!-- Footer -->
        <div class="flex justify-end border-t border-black/8 bg-slate-50/70 px-6 py-3">
          <Button variant="outline" size="sm" @click="close" :disabled="uploading" class="h-8 text-xs">
            Cancel
          </Button>
        </div>
      </div>
    </div>
  </Teleport>
</template>
