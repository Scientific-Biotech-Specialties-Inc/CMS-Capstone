<script setup lang="ts">
import { onMounted, ref } from 'vue'
import {
  Database,
  Cloud,
  Download,
  Trash2,
  Play,
  Save,
  Loader2,
  ShieldCheck,
  Clock,
  HardDrive,
} from 'lucide-vue-next'
import SettingCard from '@/components/shared/SettingCard.vue'
import ToggleRow from '@/components/shared/ToggleRow.vue'
import ConfirmationDialog from '@/components/shared/ConfirmationDialog.vue'
import { Button } from '@/components/ui/button'
import { useToast } from '@/composables/useToast'
import { useDatabaseBackups, type DatabaseBackupRecord } from '@/composables/useDatabaseBackups'

const { success, error: errorToast } = useToast()
const {
  settings,
  backups,
  storageLabel,
  loading,
  saving,
  runningType,
  deletingId,
  downloadingId,
  fetchBackups,
  saveSettings,
  runBackup,
  downloadBackup,
  deleteBackup,
} = useDatabaseBackups()

const pendingDelete = ref<DatabaseBackupRecord | null>(null)

onMounted(async () => {
  const ok = await fetchBackups()
  if (!ok) {
    errorToast('Failed to load backups', 'Could not fetch database backup settings and history.')
  }
})

async function handleSaveSettings() {
  const res = await saveSettings()
  if (res.ok) {
    success('Backup schedule saved', 'Monthly full and daily differential backup settings updated.')
  } else {
    errorToast('Save failed', res.message ?? 'Could not update backup settings.')
  }
}

async function handleRun(type: 'full' | 'differential') {
  const res = await runBackup(type)
  if (res.ok && res.record) {
    const label = res.record.type === 'full' ? 'Full' : 'Differential'
    success(`${label} backup completed`, `${res.record.file_name} (${res.record.record_count} records)`)
  } else {
    errorToast('Backup failed', res.message ?? 'Database backup could not be completed.')
  }
}

async function handleDownload(record: DatabaseBackupRecord) {
  const ok = await downloadBackup(record)
  if (!ok) {
    errorToast('Download failed', 'Could not download the backup archive.')
  }
}

async function confirmDelete() {
  if (!pendingDelete.value) return
  const target = pendingDelete.value
  const res = await deleteBackup(target.id)
  pendingDelete.value = null
  if (res.ok) {
    success('Backup deleted', `${target.file_name ?? 'Archive'} was removed from storage.`)
  } else {
    errorToast('Delete blocked', res.message ?? 'Could not delete this backup archive.')
  }
}

function formatBytes(bytes: number): string {
  if (!bytes || bytes <= 0) return '0 B'
  if (bytes >= 1024 * 1024) return `${(bytes / (1024 * 1024)).toFixed(2)} MB`
  if (bytes >= 1024) return `${(bytes / 1024).toFixed(1)} KB`
  return `${bytes} B`
}

function formatDate(iso: string | null): string {
  if (!iso) return '—'
  const dt = new Date(iso)
  return Number.isNaN(dt.getTime()) ? iso : dt.toLocaleString()
}
</script>

<template>
  <div class="space-y-6 font-poppins">
    <!-- Loading Skeleton -->
    <div v-if="loading" class="space-y-4">
      <div class="h-24 rounded-xl bg-slate-100 animate-pulse" />
      <div class="h-64 rounded-xl bg-slate-100 animate-pulse" />
      <div class="h-48 rounded-xl bg-slate-100 animate-pulse" />
    </div>

    <template v-else>
      <!-- Azure & Storage Target Banner -->
      <div class="rounded-xl border border-blue-200 bg-blue-50/70 p-4 flex flex-wrap items-start justify-between gap-4">
        <div class="flex items-start gap-3 min-w-0">
          <span class="inline-flex size-10 shrink-0 items-center justify-center rounded-lg bg-white border border-blue-200 text-brand-blue">
            <Cloud class="size-5" />
          </span>
          <div class="min-w-0">
            <h2 class="text-sm font-bold text-brand-navy">Hybrid Cloud &amp; Application Backup</h2>
            <p class="mt-1 text-xs font-montserrat text-slate-600 leading-relaxed">
              Logical snapshots are compressed (<span class="font-mono">.json.gz</span>), checksummed with <span class="font-mono">SHA-256</span>, and stored on
              <strong class="text-slate-800">{{ storageLabel }}</strong>. In Microsoft Azure, pair this schedule with Azure Database for MySQL Flexible Server automated PITR snapshots.
            </p>
          </div>
        </div>
        <span class="inline-flex items-center gap-1.5 rounded-full border border-blue-200 bg-white px-3 py-1 text-xs font-semibold text-brand-navy shrink-0">
          <HardDrive class="size-3.5 text-brand-blue" />
          {{ storageLabel }}
        </span>
      </div>

      <!-- Automated Backup Schedule Card -->
      <SettingCard
        title="Automated Backup Schedule"
        description="Configure monthly full backups, daily differential backups, and archive retention."
        :icon="Database"
        icon-bg="bg-brand-navy/8"
        icon-color="text-brand-navy"
      >
        <div class="divide-y divide-black/5">
          <ToggleRow
            v-model="settings.enabled"
            label="Enable Automatic Backups"
            description="Run scheduled monthly full backups and daily differential backups automatically."
          />

          <div class="px-6 py-5 space-y-5" :class="!settings.enabled ? 'opacity-50 pointer-events-none' : ''">
            <!-- Monthly Full Backup -->
            <div class="rounded-xl border border-slate-200 bg-slate-50/60 p-4 space-y-4">
              <div class="flex items-center justify-between gap-2">
                <div>
                  <h3 class="text-sm font-semibold text-slate-800">Monthly Full Backup</h3>
                  <p class="text-xs font-montserrat text-slate-500">Exports a complete snapshot of all contract-management tables and document metadata.</p>
                </div>
                <span class="rounded-full border border-blue-200 bg-blue-50 px-2.5 py-0.5 text-[11px] font-semibold text-brand-navy">
                  Monthly
                </span>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                  <label class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Day of Month (1–28)</label>
                  <input
                    v-model.number="settings.full_backup_day"
                    type="number"
                    min="1"
                    max="28"
                    class="w-full mt-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:border-brand-blue focus:outline-none"
                  />
                </div>
                <div>
                  <label class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Run Time ({{ settings.timezone }})</label>
                  <input
                    v-model="settings.full_backup_time"
                    type="time"
                    class="w-full mt-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:border-brand-blue focus:outline-none"
                  />
                </div>
              </div>
            </div>

            <!-- Daily Differential Backup -->
            <div class="rounded-xl border border-slate-200 bg-slate-50/60 p-4 space-y-4">
              <div class="flex items-center justify-between gap-2">
                <div>
                  <h3 class="text-sm font-semibold text-slate-800">Daily Differential Backup</h3>
                  <p class="text-xs font-montserrat text-slate-500">Exports only records created or updated since the last completed Monthly Full Backup.</p>
                </div>
                <label class="inline-flex items-center gap-2 text-xs font-semibold text-slate-700 cursor-pointer">
                  <input v-model="settings.differential_enabled" type="checkbox" class="size-4 accent-brand-navy rounded" />
                  Enabled
                </label>
              </div>
              <div class="grid grid-cols-1 sm:grid-cols-2 gap-4" :class="!settings.differential_enabled ? 'opacity-50 pointer-events-none' : ''">
                <div>
                  <label class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Daily Run Time ({{ settings.timezone }})</label>
                  <input
                    v-model="settings.differential_time"
                    type="time"
                    class="w-full mt-1.5 rounded-lg border border-slate-200 bg-white px-3 py-2 text-sm text-slate-800 focus:border-brand-blue focus:outline-none"
                  />
                </div>
                <div>
                  <label class="text-[11px] font-semibold text-slate-500 uppercase tracking-wider">Retention Period</label>
                  <div class="relative mt-1.5">
                    <input
                      v-model.number="settings.retention_days"
                      type="number"
                      min="7"
                      max="3650"
                      class="w-full rounded-lg border border-slate-200 bg-white px-3 py-2 pr-14 text-sm text-slate-800 focus:border-brand-blue focus:outline-none"
                    />
                    <span class="absolute right-3 top-1/2 -translate-y-1/2 text-xs text-slate-400 pointer-events-none">days</span>
                  </div>
                </div>
              </div>
            </div>
          </div>

          <div class="px-6 py-4 bg-slate-50/50 flex justify-end">
            <Button
              type="button"
              :disabled="saving"
              class="bg-brand-navy hover:bg-brand-dark text-white text-xs font-semibold px-4 h-9"
              @click="handleSaveSettings"
            >
              <Loader2 v-if="saving" class="size-3.5 animate-spin" />
              <Save v-else class="size-3.5" />
              {{ saving ? 'Saving...' : 'Save Backup Settings' }}
            </Button>
          </div>
        </div>
      </SettingCard>

      <!-- Manual Trigger & Backup History -->
      <div class="rounded-xl border border-black/8 bg-white shadow-sm overflow-hidden">
        <div class="px-6 py-4 border-b border-black/5 flex flex-wrap items-center justify-between gap-4">
          <div class="flex items-center gap-2.5">
            <span class="inline-flex size-9 items-center justify-center rounded-lg bg-brand-blue/10 text-brand-blue">
              <Clock class="size-4.5" />
            </span>
            <div>
              <h2 class="text-sm font-bold text-slate-800">Backup History &amp; Manual Run</h2>
              <p class="text-xs font-montserrat text-slate-500">Trigger an on-demand backup or download verified archives.</p>
            </div>
          </div>

          <div class="flex flex-wrap items-center gap-2">
            <Button
              type="button"
              variant="outline"
              size="sm"
              :disabled="runningType !== null"
              class="h-9 text-xs font-semibold border-brand-navy/25 text-brand-navy hover:bg-brand-navy/5"
              @click="handleRun('differential')"
            >
              <Loader2 v-if="runningType === 'differential'" class="size-3.5 animate-spin" />
              <Play v-else class="size-3.5" />
              Run Differential Backup
            </Button>
            <Button
              type="button"
              size="sm"
              :disabled="runningType !== null"
              class="h-9 text-xs font-semibold bg-brand-navy hover:bg-brand-dark text-white"
              @click="handleRun('full')"
            >
              <Loader2 v-if="runningType === 'full'" class="size-3.5 animate-spin" />
              <Play v-else class="size-3.5" />
              Run Full Backup
            </Button>
          </div>
        </div>

        <div v-if="!backups.length" class="p-10 text-center space-y-2">
          <Database class="size-8 text-slate-300 mx-auto" />
          <p class="text-sm font-semibold text-slate-700">No backups recorded yet</p>
          <p class="text-xs font-montserrat text-slate-500">Click "Run Full Backup" to create your first baseline snapshot.</p>
        </div>

        <div v-else class="overflow-x-auto">
          <table class="w-full text-left text-xs">
            <thead class="bg-slate-50 border-b border-slate-200 text-slate-500 font-semibold">
              <tr>
                <th class="px-6 py-3">Date &amp; Archive</th>
                <th class="px-4 py-3">Type</th>
                <th class="px-4 py-3">Trigger</th>
                <th class="px-4 py-3">Records &amp; Size</th>
                <th class="px-4 py-3">Integrity</th>
                <th class="px-4 py-3">Status</th>
                <th class="px-6 py-3 text-right">Actions</th>
              </tr>
            </thead>
            <tbody class="divide-y divide-slate-100">
              <tr v-for="b in backups" :key="b.id" class="hover:bg-slate-50/60">
                <td class="px-6 py-3.5">
                  <p class="font-semibold text-slate-800">{{ b.file_name || 'Backup failed' }}</p>
                  <p class="text-[11px] font-montserrat text-slate-500 mt-0.5">{{ formatDate(b.completed_at || b.created_at) }}</p>
                </td>
                <td class="px-4 py-3.5">
                  <span
                    class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[11px] font-semibold"
                    :class="b.type === 'full' ? 'bg-blue-50 text-brand-navy border-blue-200' : 'bg-slate-100 text-slate-700 border-slate-200'"
                  >
                    {{ b.type === 'full' ? 'Full' : 'Differential' }}
                  </span>
                </td>
                <td class="px-4 py-3.5 text-slate-600">
                  {{ b.trigger === 'scheduled' ? 'Scheduled' : 'Manual' }}
                </td>
                <td class="px-4 py-3.5">
                  <p class="font-semibold text-slate-800 tabular-nums">{{ b.record_count.toLocaleString() }} rows</p>
                  <p class="text-[11px] font-montserrat text-slate-500 tabular-nums">{{ formatBytes(b.file_size) }}</p>
                </td>
                <td class="px-4 py-3.5">
                  <span v-if="b.sha256" class="inline-flex items-center gap-1 font-mono text-[11px] text-emerald-700" :title="b.sha256">
                    <ShieldCheck class="size-3.5 shrink-0" />
                    {{ b.sha256.slice(0, 8) }}…
                  </span>
                  <span v-else class="text-slate-400">—</span>
                </td>
                <td class="px-4 py-3.5">
                  <span
                    class="inline-flex items-center rounded-full border px-2.5 py-0.5 text-[11px] font-semibold"
                    :class="b.status === 'completed' ? 'bg-emerald-50 text-emerald-700 border-emerald-200' : 'bg-red-50 text-red-700 border-red-200'"
                  >
                    {{ b.status === 'completed' ? 'Completed' : 'Failed' }}
                  </span>
                </td>
                <td class="px-6 py-3.5 text-right">
                  <div class="inline-flex items-center gap-1.5">
                    <Button
                      v-if="b.status === 'completed'"
                      type="button"
                      variant="outline"
                      size="sm"
                      class="h-8 px-2.5 text-xs"
                      :disabled="downloadingId === b.id"
                      @click="handleDownload(b)"
                    >
                      <Loader2 v-if="downloadingId === b.id" class="size-3.5 animate-spin" />
                      <Download v-else class="size-3.5" />
                      Download
                    </Button>
                    <Button
                      type="button"
                      variant="outline"
                      size="sm"
                      class="h-8 px-2.5 text-xs text-red-600 border-red-200 hover:bg-red-50 hover:text-red-700"
                      :disabled="deletingId === b.id"
                      @click="pendingDelete = b"
                    >
                      <Loader2 v-if="deletingId === b.id" class="size-3.5 animate-spin" />
                      <Trash2 v-else class="size-3.5" />
                    </Button>
                  </div>
                </td>
              </tr>
            </tbody>
          </table>
        </div>
      </div>
    </template>

    <ConfirmationDialog
      :open="pendingDelete !== null"
      title="Delete Backup Archive"
      :description="`Permanently delete ${pendingDelete?.file_name ?? 'this backup archive'} from storage? This action cannot be undone.`"
      confirm-label="Delete"
      variant="destructive"
      :loading="deletingId !== null"
      @update:open="open => { if (!open) pendingDelete = null }"
      @confirm="confirmDelete"
    />
  </div>
</template>
