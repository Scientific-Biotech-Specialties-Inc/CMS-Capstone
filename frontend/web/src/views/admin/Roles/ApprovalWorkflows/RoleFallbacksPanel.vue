<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { Loader2, Plus, ShieldAlert, Trash2 } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog'
import { useToast } from '@/composables/useToast'
import { useWorkflowBuilder } from '@/composables/useWorkflowBuilder'
import { useApprovalCoverage } from '@/composables/useApprovalCoverage'
import type { AssignableRole, RoleFallbackRule } from '@/types/workflow'

const { success, error: toastError } = useToast()
const { fetchAssignableRoles } = useWorkflowBuilder()
const { fallbacks, users, loadingFallbacks, saving, error, fetchFallbacks, fetchUsers, saveFallback, deleteFallback } = useApprovalCoverage()

const roles = ref<AssignableRole[]>([])
const showModal = ref(false)
const deletingRule = ref<RoleFallbackRule | null>(null)
const deleteReason = ref('')
const form = reactive({
  authRoleId: '' as number | '',
  mode: 'role' as 'role' | 'user',
  fallbackRoleId: '' as number | '',
  fallbackUserId: '' as number | '',
  reason: '',
})

const fallbackTargetOptions = computed(() =>
  roles.value.filter(r => r.id !== Number(form.authRoleId)),
)

async function load() {
  const [loadedRoles] = await Promise.all([fetchAssignableRoles(), fetchFallbacks(), fetchUsers()])
  if (loadedRoles) roles.value = loadedRoles
}

function openAdd() {
  form.authRoleId = ''
  form.mode = 'role'
  form.fallbackRoleId = ''
  form.fallbackUserId = ''
  form.reason = ''
  showModal.value = true
}

function openEdit(rule: RoleFallbackRule) {
  form.authRoleId = rule.auth_role_id
  form.mode = rule.fallback_user_id ? 'user' : 'role'
  form.fallbackRoleId = rule.fallback_role_id ?? ''
  form.fallbackUserId = rule.fallback_user_id ?? ''
  form.reason = ''
  showModal.value = true
}

function openDelete(rule: RoleFallbackRule) {
  deletingRule.value = rule
  deleteReason.value = ''
}

async function handleSave() {
  if (!form.authRoleId) return
  if (form.reason.trim().length < 5) {
    toastError('Reason required', 'Enter at least 5 characters explaining this fallback change.')
    return
  }
  const primary = roles.value.find(r => r.id === Number(form.authRoleId))
  const fbRole = form.mode === 'role' ? roles.value.find(r => r.id === Number(form.fallbackRoleId)) : null
  const fbUser = form.mode === 'user' ? users.value.find(u => u.id === Number(form.fallbackUserId)) : null

  try {
    await saveFallback(Number(form.authRoleId), {
      role_name_snapshot: primary?.name ?? undefined,
      fallback_role_id: fbRole ? fbRole.id : null,
      fallback_role_name: fbRole ? fbRole.name : null,
      fallback_user_id: fbUser ? fbUser.id : null,
      fallback_user_name: fbUser ? `${fbUser.first_name} ${fbUser.last_name}`.trim() || fbUser.email : null,
      is_active: true,
      reason: form.reason.trim(),
    })
    showModal.value = false
    success('Fallback rule saved', 'Contracts hitting an empty role will route automatically.')
  } catch (err: any) {
    toastError('Could not save fallback rule', err?.message ?? 'Something went wrong.')
  }
}

async function handleDelete() {
  if (!deletingRule.value) return
  if (deleteReason.value.trim().length < 5) {
    toastError('Reason required', 'Enter at least 5 characters explaining why this rule is removed.')
    return
  }
  try {
    await deleteFallback(deletingRule.value.auth_role_id, deleteReason.value.trim())
    deletingRule.value = null
    success('Fallback removed', 'Role fallback rule deleted.')
  } catch (err: any) {
    toastError('Delete failed', err?.message ?? 'Could not remove fallback rule.')
  }
}

onMounted(load)
</script>

<template>
  <div class="space-y-4">
    <div class="flex flex-wrap items-start justify-between gap-4">
      <div>
        <h3 class="text-sm font-semibold text-slate-800">Automatic Role Fallbacks</h3>
        <p class="mt-1 font-montserrat text-xs text-slate-500">
          When a workflow step reaches a role with zero active holders, route it to a backup role or user without editing any workflow.
        </p>
      </div>
      <Button class="h-9 px-3.5 text-sm bg-brand-navy hover:bg-brand-dark text-white" @click="openAdd">
        <Plus class="w-4 h-4 mr-1.5" /> Add Fallback Rule
      </Button>
    </div>

    <div v-if="loadingFallbacks" class="space-y-2 rounded-xl border border-slate-200 bg-white p-4">
      <div v-for="i in 3" :key="i" class="h-10 animate-pulse rounded-lg bg-slate-100" />
    </div>

    <div v-else-if="error" class="rounded-xl border border-red-200 bg-red-50 p-4 text-sm text-red-700">
      {{ error }}
    </div>

    <div v-else-if="!fallbacks.length" class="rounded-xl border border-slate-200 bg-white p-8 text-center">
      <ShieldAlert class="w-8 h-8 text-slate-400 mx-auto mb-2" />
      <p class="text-sm font-semibold text-slate-800">No role fallback rules configured</p>
      <p class="text-xs text-slate-500 mt-1">
        Add a fallback rule (for example, Manager → CEO) so contracts never stall if a role becomes empty.
      </p>
    </div>

    <div v-else class="overflow-hidden rounded-xl border border-slate-200 bg-white">
      <table class="w-full text-left text-sm">
        <thead class="bg-slate-50 text-xs font-semibold uppercase tracking-wide text-slate-400">
          <tr>
            <th class="px-4 py-3">Primary Role</th>
            <th class="px-4 py-3">Automatic Backup</th>
            <th class="px-4 py-3">Status</th>
            <th class="px-4 py-3 text-right">Actions</th>
          </tr>
        </thead>
        <tbody class="divide-y divide-slate-100">
          <tr v-for="rule in fallbacks" :key="rule.id" class="hover:bg-slate-50/70">
            <td class="px-4 py-3 font-semibold text-slate-800">
              {{ rule.role_name_snapshot || `Role #${rule.auth_role_id}` }}
            </td>
            <td class="px-4 py-3 text-slate-600">
              <span v-if="rule.fallback_user_name">Backup User: {{ rule.fallback_user_name }}</span>
              <span v-else-if="rule.fallback_role_name">Backup Role: {{ rule.fallback_role_name }}</span>
              <span v-else class="text-slate-400">Unset</span>
            </td>
            <td class="px-4 py-3">
              <span class="inline-flex rounded-full px-2.5 py-0.5 text-xs font-semibold bg-emerald-50 text-emerald-700 border border-emerald-200">
                {{ rule.is_active ? 'Active' : 'Inactive' }}
              </span>
            </td>
            <td class="px-4 py-3 text-right space-x-2">
              <Button variant="outline" size="sm" @click="openEdit(rule)">Edit</Button>
              <Button variant="outline" size="sm" class="text-red-600 hover:bg-red-50" @click="openDelete(rule)">
                <Trash2 class="w-3.5 h-3.5" />
              </Button>
            </td>
          </tr>
        </tbody>
      </table>
    </div>

    <Dialog v-model:open="showModal">
      <DialogContent class="rounded-2xl p-6 max-w-md">
        <DialogHeader>
          <DialogTitle class="text-lg font-bold text-slate-800">Configure Role Fallback</DialogTitle>
          <DialogDescription class="text-xs text-slate-500">
            Used automatically whenever the primary role has zero active holders.
          </DialogDescription>
        </DialogHeader>
        <form class="space-y-4 mt-2" @submit.prevent="handleSave">
          <div class="space-y-1.5">
            <label class="text-xs font-semibold text-slate-700">Primary Role</label>
            <select v-model="form.authRoleId" required class="w-full h-10 rounded-lg border border-slate-200 px-3 text-sm bg-white">
              <option value="" disabled>Select role</option>
              <option v-for="r in roles" :key="r.id" :value="r.id">{{ r.name }}</option>
            </select>
          </div>

          <div class="flex gap-2">
            <button type="button" class="flex-1 h-9 rounded-lg border text-xs font-semibold"
              :class="form.mode === 'role' ? 'border-brand-navy bg-blue-50 text-brand-navy' : 'border-slate-200 text-slate-600'"
              @click="form.mode = 'role'">
              Fallback Role
            </button>
            <button type="button" class="flex-1 h-9 rounded-lg border text-xs font-semibold"
              :class="form.mode === 'user' ? 'border-brand-navy bg-blue-50 text-brand-navy' : 'border-slate-200 text-slate-600'"
              @click="form.mode = 'user'">
              Backup User
            </button>
          </div>

          <div v-if="form.mode === 'role'" class="space-y-1.5">
            <label class="text-xs font-semibold text-slate-700">Backup Role</label>
            <select v-model="form.fallbackRoleId" required class="w-full h-10 rounded-lg border border-slate-200 px-3 text-sm bg-white">
              <option value="" disabled>Select backup role</option>
              <option v-for="r in fallbackTargetOptions" :key="r.id" :value="r.id">{{ r.name }}</option>
            </select>
          </div>

          <div v-else class="space-y-1.5">
            <label class="text-xs font-semibold text-slate-700">Backup User</label>
            <select v-model="form.fallbackUserId" required class="w-full h-10 rounded-lg border border-slate-200 px-3 text-sm bg-white">
              <option value="" disabled>Select active user</option>
              <option v-for="u in users" :key="u.id" :value="u.id">
                {{ `${u.first_name} ${u.last_name}`.trim() || u.email }} ({{ u.role || 'User' }})
              </option>
            </select>
          </div>

          <div class="space-y-1.5">
            <label class="text-xs font-semibold text-slate-700">Reason / Remark <span class="text-red-500">*</span></label>
            <textarea v-model="form.reason" rows="3" required minlength="5" maxlength="500"
              placeholder="Explain why this fallback rule is being added or updated..."
              class="w-full rounded-lg border border-slate-200 p-2.5 text-sm" />
          </div>

          <div class="flex justify-end gap-2 pt-2">
            <Button type="button" variant="outline" :disabled="saving" @click="showModal = false">Cancel</Button>
            <Button type="submit" :disabled="saving" class="bg-brand-navy hover:bg-brand-dark text-white">
              <Loader2 v-if="saving" class="w-4 h-4 mr-1.5 animate-spin" />
              Save Fallback
            </Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>

    <Dialog :open="deletingRule !== null" @update:open="val => { if (!val && !saving) deletingRule = null }">
      <DialogContent v-if="deletingRule" class="rounded-2xl p-6 max-w-md">
        <DialogHeader>
          <DialogTitle class="text-lg font-bold text-slate-800">Remove Role Fallback</DialogTitle>
          <DialogDescription class="text-xs text-slate-500">
            Removing fallback for {{ deletingRule.role_name_snapshot || `Role #${deletingRule.auth_role_id}` }}.
          </DialogDescription>
        </DialogHeader>
        <form class="space-y-4 mt-2" @submit.prevent="handleDelete">
          <div class="space-y-1.5">
            <label class="text-xs font-semibold text-slate-700">Reason / Remark <span class="text-red-500">*</span></label>
            <textarea v-model="deleteReason" rows="3" required minlength="5" maxlength="500"
              placeholder="Explain why this fallback rule is being removed..."
              class="w-full rounded-lg border border-slate-200 p-2.5 text-sm" />
          </div>
          <div class="flex justify-end gap-2">
            <Button type="button" variant="outline" :disabled="saving" @click="deletingRule = null">Cancel</Button>
            <Button type="submit" :disabled="saving" class="bg-red-600 hover:bg-red-700 text-white">
              <Loader2 v-if="saving" class="w-4 h-4 mr-1.5 animate-spin" />
              Remove Fallback
            </Button>
          </div>
        </form>
      </DialogContent>
    </Dialog>
  </div>
</template>
