<script setup lang="ts">
import {
  Building2, Truck, Briefcase, Globe, Hash, FileText,
  User, Phone, Mail, MapPin, CheckCircle2,
} from 'lucide-vue-next'
import type { SavedSuggestedVendor } from '@/types/vendorSuggestion'

defineProps<{
  vendor: SavedSuggestedVendor
}>()
</script>

<template>
  <section
    class="bg-white rounded-xl border border-slate-200 shadow-sm overflow-hidden font-poppins"
    aria-label="Saved vendor details"
  >
    <!-- Header Summary -->
    <div class="p-6 border-b border-slate-100 flex flex-wrap items-center justify-between gap-4">
      <div class="flex items-center gap-4 min-w-0">
        <div class="w-12 h-12 rounded-xl flex items-center justify-center shrink-0 bg-[#EFF6FF] text-[#252578]">
          <Truck v-if="vendor.vendorType === 'supplier'" class="w-6 h-6" />
          <Building2 v-else class="w-6 h-6" />
        </div>
        <div class="min-w-0">
          <h2 class="text-lg font-bold text-[#1E293B] truncate">{{ vendor.name }}</h2>
          <p class="text-xs font-montserrat text-[#8D8B8F] mt-0.5 truncate">
            {{ vendor.industry || '—' }}
          </p>
        </div>
      </div>

      <div class="flex flex-wrap items-center gap-2 shrink-0">
        <span class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold bg-[#EFF6FF] text-[#252578] border border-[#2E85D8]/25">
          {{ vendor.vendorType === 'supplier' ? 'Supplier' : 'Business Partner' }}
        </span>
        <span
          v-if="vendor.vendorType === 'partner' && vendor.classTier"
          class="inline-flex items-center px-3 py-1 rounded-full text-xs font-semibold bg-slate-100 text-[#1E293B] border border-slate-200"
        >
          {{ vendor.classTier }}
        </span>
        <span class="inline-flex items-center gap-1.5 px-3 py-1 rounded-full text-xs font-semibold bg-[#ECFDF5] text-[#10B981] border border-[#6EE7B7]">
          <CheckCircle2 class="w-3.5 h-3.5" />
          Active
        </span>
      </div>
    </div>

    <!-- Read-only Organization Details -->
    <div class="p-6 border-b border-slate-100">
      <h3 class="text-xs font-semibold text-[#94A3B8] uppercase tracking-wider mb-4">
        Organization Details
      </h3>
      <dl class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-6">
        <div class="space-y-1 min-w-0">
          <dt class="flex items-center gap-1.5 text-[11px] font-semibold text-[#8086A3] uppercase tracking-wider">
            <Briefcase class="w-3.5 h-3.5" /> Industry
          </dt>
          <dd class="text-sm font-medium text-[#1E293B] break-words">{{ vendor.industry || '—' }}</dd>
        </div>

        <div class="space-y-1 min-w-0">
          <dt class="flex items-center gap-1.5 text-[11px] font-semibold text-[#8086A3] uppercase tracking-wider">
            <Globe class="w-3.5 h-3.5" /> Region
          </dt>
          <dd class="text-sm font-medium text-[#1E293B]">{{ vendor.region || '—' }}</dd>
        </div>

        <div class="space-y-1 min-w-0">
          <dt class="flex items-center gap-1.5 text-[11px] font-semibold text-[#8086A3] uppercase tracking-wider">
            <Hash class="w-3.5 h-3.5" /> Record Type
          </dt>
          <dd class="text-sm font-medium text-[#1E293B]">
            {{ vendor.vendorType === 'supplier' ? 'Supplier' : 'Business Partner' }}
          </dd>
        </div>

        <div class="space-y-1 min-w-0">
          <dt class="flex items-center gap-1.5 text-[11px] font-semibold text-[#8086A3] uppercase tracking-wider">
            <FileText class="w-3.5 h-3.5" />
            {{ vendor.vendorType === 'supplier' ? 'TIN Number' : 'Class Tier' }}
          </dt>
          <dd class="text-sm font-medium text-[#1E293B] break-words">
            {{ vendor.vendorType === 'supplier' ? (vendor.tinNumber || '—') : (vendor.classTier || 'Class C') }}
          </dd>
        </div>
      </dl>
    </div>

    <!-- Read-only Contact Details -->
    <div class="p-6">
      <h3 class="text-xs font-semibold text-[#94A3B8] uppercase tracking-wider mb-4">
        Contact Information
      </h3>
      <dl class="grid grid-cols-1 md:grid-cols-2 gap-6">
        <div class="flex items-start gap-3 min-w-0">
          <User class="w-4 h-4 text-[#8D8B8F] shrink-0 mt-0.5" />
          <div class="min-w-0">
            <dt class="text-[11px] font-semibold text-[#8086A3] uppercase tracking-wider">Contact Person</dt>
            <dd class="text-sm font-medium text-[#1E293B] mt-0.5 break-words">{{ vendor.contactPerson || '—' }}</dd>
          </div>
        </div>

        <div class="flex items-start gap-3 min-w-0">
          <Phone class="w-4 h-4 text-[#8D8B8F] shrink-0 mt-0.5" />
          <div class="min-w-0">
            <dt class="text-[11px] font-semibold text-[#8086A3] uppercase tracking-wider">Phone</dt>
            <dd class="text-sm font-medium text-[#1E293B] mt-0.5 break-words">{{ vendor.phone || '—' }}</dd>
          </div>
        </div>

        <div class="flex items-start gap-3 min-w-0">
          <Mail class="w-4 h-4 text-[#8D8B8F] shrink-0 mt-0.5" />
          <div class="min-w-0">
            <dt class="text-[11px] font-semibold text-[#8086A3] uppercase tracking-wider">Email</dt>
            <dd class="text-sm font-medium text-[#1E293B] mt-0.5 break-all">{{ vendor.email || '—' }}</dd>
          </div>
        </div>

        <div class="flex items-start gap-3 min-w-0">
          <MapPin class="w-4 h-4 text-[#8D8B8F] shrink-0 mt-0.5" />
          <div class="min-w-0">
            <dt class="text-[11px] font-semibold text-[#8086A3] uppercase tracking-wider">Address</dt>
            <dd class="text-sm font-medium text-[#1E293B] mt-0.5 break-words">{{ vendor.address || '—' }}</dd>
          </div>
        </div>
      </dl>
    </div>
  </section>
</template>
