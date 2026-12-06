import { reactive, ref } from 'vue'
import { useAuth } from './useAuth'

export interface BackupSettings {
  enabled: boolean
  full_backup_day: number
  full_backup_time: string
  differential_enabled: boolean
  differential_time: string
  retention_days: number
  timezone: string
  updated_at?: string | null
}

export interface DatabaseBackupRecord {
  id: number
  uuid: string
  type: 'full' | 'differential'
  trigger: 'manual' | 'scheduled'
  status: 'completed' | 'failed'
  base_backup_id: number | null
  base_backup_name: string | null
  storage_disk: string
  file_name: string | null
  file_size: number
  sha256: string | null
  tables_included: string[]
  record_count: number
  error_message: string | null
  completed_at: string | null
  created_at: string | null
}

const BASE_URL = import.meta.env.VITE_CONTRACT_API_URL as string

export function useDatabaseBackups() {
  const { state: authState } = useAuth()

  const settings = reactive<BackupSettings>({
    enabled: true,
    full_backup_day: 1,
    full_backup_time: '02:00',
    differential_enabled: true,
    differential_time: '02:00',
    retention_days: 90,
    timezone: 'Asia/Manila',
    updated_at: null,
  })

  const backups = ref<DatabaseBackupRecord[]>([])
  const storageDisk = ref('local')
  const storageLabel = ref('Local Container Storage')
  const loading = ref(false)
  const saving = ref(false)
  const runningType = ref<'full' | 'differential' | null>(null)
  const deletingId = ref<number | null>(null)
  const downloadingId = ref<number | null>(null)

  function headers(json = true): HeadersInit {
    return {
      Accept: 'application/json',
      ...(json ? { 'Content-Type': 'application/json' } : {}),
      ...(authState.token ? { Authorization: `Bearer ${authState.token}` } : {}),
    }
  }

  async function fetchBackups(): Promise<boolean> {
    loading.value = true
    try {
      const res = await fetch(`${BASE_URL}/admin/backups`, { headers: headers(false) })
      if (!res.ok) return false
      const json = await res.json()
      const data = json.data
      if (data?.settings) {
        Object.assign(settings, data.settings)
      }
      backups.value = Array.isArray(data?.backups) ? data.backups : []
      storageDisk.value = data?.storage_disk ?? 'local'
      storageLabel.value = data?.storage_label ?? 'Local Container Storage'
      return true
    } catch {
      return false
    } finally {
      loading.value = false
    }
  }

  async function saveSettings(): Promise<{ ok: boolean; message?: string }> {
    saving.value = true
    try {
      const res = await fetch(`${BASE_URL}/admin/backups/settings`, {
        method: 'PUT',
        headers: headers(true),
        body: JSON.stringify({
          enabled: settings.enabled,
          full_backup_day: Number(settings.full_backup_day),
          full_backup_time: settings.full_backup_time,
          differential_enabled: settings.differential_enabled,
          differential_time: settings.differential_time,
          retention_days: Number(settings.retention_days),
          timezone: settings.timezone,
        }),
      })
      const json = await res.json()
      if (!res.ok) {
        return { ok: false, message: json.message ?? 'Failed to save backup settings.' }
      }
      if (json.data) Object.assign(settings, json.data)
      return { ok: true }
    } catch {
      return { ok: false, message: 'Network error while saving backup settings.' }
    } finally {
      saving.value = false
    }
  }

  async function runBackup(type: 'full' | 'differential'): Promise<{ ok: boolean; record?: DatabaseBackupRecord; message?: string }> {
    runningType.value = type
    try {
      const res = await fetch(`${BASE_URL}/admin/backups/run`, {
        method: 'POST',
        headers: headers(true),
        body: JSON.stringify({ type }),
      })
      const json = await res.json()
      if (!res.ok) {
        await fetchBackups()
        return { ok: false, message: json.message ?? 'Database backup failed.' }
      }
      const created = json.data as DatabaseBackupRecord
      backups.value = [created, ...backups.value]
      return { ok: true, record: created }
    } catch {
      return { ok: false, message: 'Network error while running backup.' }
    } finally {
      runningType.value = null
    }
  }

  async function downloadBackup(record: DatabaseBackupRecord): Promise<boolean> {
    downloadingId.value = record.id
    try {
      const res = await fetch(`${BASE_URL}/admin/backups/${record.id}/download`, {
        headers: headers(false),
      })
      if (!res.ok) return false
      const blob = await res.blob()
      const url = URL.createObjectURL(blob)
      const a = document.createElement('a')
      a.href = url
      a.download = record.file_name || `backup-${record.id}.json.gz`
      document.body.appendChild(a)
      a.click()
      document.body.removeChild(a)
      URL.revokeObjectURL(url)
      return true
    } catch {
      return false
    } finally {
      downloadingId.value = null
    }
  }

  async function deleteBackup(id: number): Promise<{ ok: boolean; message?: string }> {
    deletingId.value = id
    try {
      const res = await fetch(`${BASE_URL}/admin/backups/${id}`, {
        method: 'DELETE',
        headers: headers(false),
      })
      const json = await res.json()
      if (!res.ok) {
        return { ok: false, message: json.message ?? 'Failed to delete backup.' }
      }
      backups.value = backups.value.filter(b => b.id !== id)
      return { ok: true }
    } catch {
      return { ok: false, message: 'Network error while deleting backup.' }
    } finally {
      deletingId.value = null
    }
  }

  return {
    settings,
    backups,
    storageDisk,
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
  }
}
