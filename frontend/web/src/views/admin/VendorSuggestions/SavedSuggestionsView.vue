<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { ArrowLeft, CheckCircle2, Eye, Sparkles, Building2 } from 'lucide-vue-next'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/composables/useAuth'
import type { SavedSuggestedVendor } from '@/types/vendorSuggestion'
import SavedVendorReadOnlyCard from './SavedVendorReadOnlyCard.vue'

const SAVED_VENDORS_STORAGE_KEY = 'cms_saved_vendor_suggestions'

const route = useRoute()
const router = useRouter()
const { role } = useAuth()

function loadSavedVendors(): SavedSuggestedVendor[] {
  try {
    if (typeof sessionStorage === 'undefined') return []
    const raw = sessionStorage.getItem(SAVED_VENDORS_STORAGE_KEY)
    if (!raw) return []
    const parsed = JSON.parse(raw)
    return Array.isArray(parsed) ? parsed : []
  } catch {
    return []
  }
}

const savedVendors = ref<SavedSuggestedVendor[]>(loadSavedVendors())

const roleBase = computed(() => {
  if (route.path.startsWith('/manager')) return '/manager'
  if (route.path.startsWith('/sales')) return '/sales'
  if (route.path.startsWith('/admin')) return '/admin'
  if (role.value === 'Manager') return '/manager'
  if (['Sales', 'Employee', 'Finance'].includes(role.value ?? '')) return '/sales'
  return '/admin'
})

function goToPartners() {
  router.push(`${roleBase.value}/partners`)
}

function goToSuggestions() {
  router.push(`${roleBase.value}/vendor-suggestions`)
}
</script>

<template>
  <div class="p-8 space-y-6 font-poppins">
    <!-- Standard Page Header -->
    <div class="flex flex-wrap items-center justify-between gap-4">
      <div class="flex items-center gap-4 min-w-0">
        <button
          type="button"
          @click="goToPartners"
          class="flex items-center justify-center w-9 h-9 rounded-lg border border-slate-200 bg-white hover:bg-slate-50 text-slate-500 hover:text-slate-800 transition shrink-0"
          aria-label="Back to Business and Suppliers"
        >
          <ArrowLeft class="w-4 h-4" />
        </button>
        <div class="min-w-0">
          <div class="flex flex-wrap items-center gap-2">
            <h1 class="text-2xl font-bold text-[#1E293B]">
              Saved Vendor {{ savedVendors.length === 1 ? 'Details' : 'Records' }}
            </h1>
            <span class="inline-flex items-center gap-1 px-3 py-1 rounded-full text-xs font-semibold bg-slate-100 text-slate-600 border border-slate-200">
              <Eye class="w-3.5 h-3.5" />
              View Only
            </span>
          </div>
          <p class="text-sm font-montserrat text-[#8086A3] mt-1">
            Review the saved supplier or business partner details below. Editing is disabled on this summary page.
          </p>
        </div>
      </div>

      <div class="flex items-center gap-2 shrink-0">
        <Button
          type="button"
          variant="outline"
          class="h-9 px-4 text-sm border-slate-200 text-[#1E293B] hover:bg-slate-50"
          @click="goToSuggestions"
        >
          <Sparkles class="w-4 h-4 mr-1.5 text-[#2E85D8]" />
          AI Vendor Suggestions
        </Button>
        <Button
          type="button"
          class="h-9 px-5 text-sm bg-[#252578] hover:bg-[#2F2F8E] text-white"
          @click="goToPartners"
        >
          <Building2 class="w-4 h-4 mr-1.5" />
          Go to Business &amp; Suppliers
        </Button>
      </div>
    </div>

    <!-- Confirmation Banner -->
    <div
      v-if="savedVendors.length > 0"
      role="status"
      class="rounded-xl border border-[#6EE7B7] bg-[#ECFDF5] p-4 flex items-start gap-3"
    >
      <CheckCircle2 class="w-5 h-5 text-[#10B981] shrink-0 mt-0.5" />
      <div>
        <p class="text-sm font-semibold text-[#1E293B]">
          {{ savedVendors.length === 1
            ? `${savedVendors[0].name} has been saved successfully.`
            : `${savedVendors.length} vendors have been saved successfully.` }}
        </p>
        <p class="text-xs font-montserrat text-slate-600 mt-0.5">
          These details are displayed in read-only mode for verification.
        </p>
      </div>
    </div>

    <!-- Read-Only Vendor Cards -->
    <div v-if="savedVendors.length > 0" class="space-y-6">
      <SavedVendorReadOnlyCard
        v-for="vendor in savedVendors"
        :key="`${vendor.vendorType}-${vendor.candidateId}`"
        :vendor="vendor"
      />
    </div>

    <!-- Empty Fallback -->
    <div v-else class="bg-white rounded-xl border border-slate-200 shadow-sm p-12 text-center space-y-4">
      <Building2 class="w-10 h-10 text-slate-300 mx-auto" />
      <div class="space-y-1">
        <p class="text-base font-semibold text-[#1E293B]">No recently saved vendor found</p>
        <p class="text-sm font-montserrat text-[#8D8B8F]">
          Select and save a suggested vendor from AI Vendor Suggestions to view its summary here.
        </p>
      </div>
      <div class="flex items-center justify-center gap-2 pt-2">
        <Button
          type="button"
          variant="outline"
          class="h-9 px-4 text-sm border-slate-200 text-[#1E293B]"
          @click="goToSuggestions"
        >
          Back to AI Vendor Suggestions
        </Button>
        <Button
          type="button"
          class="h-9 px-5 text-sm bg-[#252578] hover:bg-[#2F2F8E] text-white"
          @click="goToPartners"
        >
          View Business &amp; Suppliers
        </Button>
      </div>
    </div>
  </div>
</template>
