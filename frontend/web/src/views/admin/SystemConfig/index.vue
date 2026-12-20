<script setup lang="ts">
import { provide, onMounted } from 'vue'
import { useUrlStringParam } from '@/composables/useUrlQueryState'
import { Save, Bell, Database, BookOpen } from 'lucide-vue-next'
import { useToast } from '@/composables/useToast'
import NotificationsTab   from './NotificationsTab.vue'
import DatabaseBackupTab  from './DatabaseBackupTab.vue'
import PlaybookClausesTab from './PlaybookClausesTab.vue'

import { useSystemConfig } from '@/composables/useSystemConfig'

const { success, error: errorToast } = useToast()

const { cfg, loading, saving, fetchConfig, saveConfig } = useSystemConfig()
const activeTab = useUrlStringParam<'notifications' | 'backups' | 'playbook'>('tab', 'notifications', ['notifications', 'backups', 'playbook'])

onMounted(async () => {
  await fetchConfig()
})

provide('cfg', cfg)

async function saveChanges() {
  const successResult = await saveConfig(cfg)
  if (successResult) {
    success('Settings saved', 'System configuration has been updated.')
  } else {
    errorToast('Error', 'Failed to update system configuration.')
  }
}
</script>

<template>
  <div class="p-8 space-y-6 font-poppins">

    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h1 class="text-xl font-semibold text-black">System Configuration</h1>
        <p class="text-sm font-montserrat text-black/45 mt-0.5">Manage system-wide notifications, automated database backups, and access controls.</p>
      </div>
      <button
        v-if="activeTab === 'notifications'"
        @click="saveChanges"
        :disabled="loading || saving"
        class="flex items-center gap-2 bg-brand-navy hover:bg-brand-dark text-white text-sm font-semibold px-4 py-2.5 rounded-lg transition-colors disabled:opacity-50"
      >
        <Save class="w-4 h-4" />
        {{ saving ? 'Saving...' : 'Save Changes' }}
      </button>
    </div>

    <!-- Tab Switcher -->
    <div class="inline-flex p-1 bg-black/5 rounded-xl border border-black/5 gap-1">
      <button
        type="button"
        @click="activeTab = 'notifications'"
        class="px-4 py-2 rounded-lg text-xs font-semibold transition-all flex items-center gap-2"
        :class="activeTab === 'notifications' ? 'bg-white text-brand-navy shadow-sm' : 'text-black/50 hover:text-black'"
      >
        <Bell class="w-3.5 h-3.5" />
        Notifications
      </button>
      <button
        type="button"
        @click="activeTab = 'backups'"
        class="px-4 py-2 rounded-lg text-xs font-semibold transition-all flex items-center gap-2"
        :class="activeTab === 'backups' ? 'bg-white text-brand-navy shadow-sm' : 'text-black/50 hover:text-black'"
      >
        <Database class="w-3.5 h-3.5" />
        Database Backup
      </button>
      <button
        type="button"
        @click="activeTab = 'playbook'"
        class="px-4 py-2 rounded-lg text-xs font-semibold transition-all flex items-center gap-2"
        :class="activeTab === 'playbook' ? 'bg-white text-brand-navy shadow-sm' : 'text-black/50 hover:text-black'"
      >
        <BookOpen class="w-3.5 h-3.5" />
        AI Playbook Clauses
      </button>
    </div>

    <NotificationsTab v-if="activeTab === 'notifications'" />
    <DatabaseBackupTab v-else-if="activeTab === 'backups'" />
    <PlaybookClausesTab v-else />

  </div>
</template>
