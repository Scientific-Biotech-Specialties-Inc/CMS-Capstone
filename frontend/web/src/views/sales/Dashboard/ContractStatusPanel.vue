<script setup lang="ts">
import { BRAND_HEX } from '@/constants/theme'
import { computed } from 'vue'
import { useRouter } from 'vue-router'
import { Plus, FileText, AlertTriangle } from 'lucide-vue-next'
import { VisXYContainer, VisStackedBar, VisAxis, VisTooltip, VisCrosshair } from '@unovis/vue'
import { Button } from '@/components/ui/button'
import { useAuth } from '@/composables/useAuth'
import { contractLifecycle } from '@/types/contract'
import type { Contract } from '@/types/contract'

const props = defineProps<{
  contracts: (Contract & { days: number })[]
  loading?: boolean
}>()

const router = useRouter()
const { hasPermission } = useAuth()

const expiringSoon = computed(() =>
  props.contracts.filter(c => contractLifecycle(c) === 'expiring').slice(0, 4)
)

type HorizonBar = { label: string; count: number; color: string }

const horizonData = computed<HorizonBar[]>(() => {
  const expired = props.contracts.filter(c => contractLifecycle(c) === 'expired').length
  const urgent = props.contracts.filter(c => contractLifecycle(c) === 'expiring' && c.days <= 14).length
  const soon = props.contracts.filter(c => contractLifecycle(c) === 'expiring' && c.days > 14).length
  const healthy = props.contracts.filter(c => contractLifecycle(c) === 'active').length
  return [
    { label: 'Expired', count: expired, color: '#EF4444' },
    { label: '0-14d', count: urgent, color: '#F59E0B' },
    { label: '15-30d', count: soon, color: BRAND_HEX.blue },
    { label: 'Active', count: healthy, color: '#10B981' },
  ]
})

const x = (_: HorizonBar, i: number) => i
const y = (d: HorizonBar) => d.count
const color = (d: HorizonBar) => d.color
const xTickFormat = (i: number) => horizonData.value[Math.round(i)]?.label ?? ''
const tooltipTemplate = (d: HorizonBar) =>
  `<div class="bg-white border border-black/10 rounded-lg shadow-lg px-2.5 py-1.5 text-xs">
    <p class="font-semibold text-black">${d.label}</p>
    <p class="text-black/55 mt-0.5 tabular-nums">${d.count} contracts</p>
  </div>`
</script>

<template>
  <div class="space-y-4">

    <!-- Contract Expiry Horizon Bar Chart -->
    <div class="bg-white rounded-lg border border-black/8 shadow-sm overflow-visible">
      <div class="px-5 pt-4 pb-3 border-b border-black/5">
        <h2 class="text-sm font-semibold text-black">My Contract Lifecycle</h2>
        <p class="text-xs text-black/40 mt-0.5">Validity distribution with hover details</p>
      </div>
      <div class="px-4 py-4 chart-hover-bars">
        <VisXYContainer :data="horizonData" :height="145">
          <VisStackedBar :x="x" :y="y" :color="color" :bar-padding="0.35" :rounded-corners="4" />
          <VisAxis type="x" :tick-format="xTickFormat" :tick-values="horizonData.map((_, i) => i)" />
          <VisAxis type="y" :num-ticks="3" :tick-format="(v: number) => String(Math.round(v))" />
          <VisTooltip :horizontal-shift="14" />
          <VisCrosshair :template="tooltipTemplate" :color="BRAND_HEX.blue" />
        </VisXYContainer>
      </div>
    </div>

    <!-- Expiring Soon (only shown when loading, or when relevant) -->
    <div v-if="loading || expiringSoon.length > 0" class="bg-white rounded-lg border border-black/8 shadow-sm overflow-hidden">
      <div class="px-5 pt-4 pb-3 border-b border-black/5 flex items-center gap-2">
        <AlertTriangle class="w-3.5 h-3.5 text-black/40 shrink-0" />
        <h2 class="text-sm font-semibold text-black">Expiring Soon</h2>
      </div>
      <div class="divide-y divide-black/4">
        <template v-if="loading">
          <div v-for="i in 3" :key="i" class="px-5 py-3 flex items-center justify-between gap-3">
            <div class="min-w-0 flex-1">
              <div class="h-3.5 w-32 bg-black/5 animate-pulse rounded mb-1"></div>
              <div class="h-3 w-16 bg-black/5 animate-pulse rounded"></div>
            </div>
            <div class="h-4 w-12 bg-black/5 animate-pulse rounded shrink-0"></div>
          </div>
        </template>
        <template v-else>
          <div v-for="c in expiringSoon" :key="c.id"
            @click="router.push('/sales/contracts/' + c.id)"
            class="px-5 py-3 flex items-center justify-between gap-3 cursor-pointer hover:bg-black/1.5 transition-colors">
            <div class="min-w-0">
              <p class="text-xs font-medium text-black truncate">{{ c.businessPartner }}</p>
              <p class="text-[10px] text-black/35 mt-0.5">{{ c.id }}</p>
            </div>
            <span class="text-xs font-semibold text-black/50 shrink-0 tabular-nums">{{ c.days }}d left</span>
          </div>
        </template>
      </div>
    </div>

    <!-- Quick Actions -->
    <div class="bg-white rounded-lg border border-black/8 shadow-sm overflow-hidden">
      <div class="px-5 pt-5 pb-4 border-b border-black/5">
        <h2 class="text-sm font-semibold text-black">Quick Actions</h2>
      </div>
      <div class="px-5 py-4 space-y-2.5">
        <Button v-if="hasPermission('cms.contracts.create')" @click="router.push('/sales/contracts/create')"
          class="w-full h-9 justify-start gap-2.5 text-sm bg-brand-navy hover:bg-brand-dark text-white">
          <Plus class="w-4 h-4" /> New Contract Request
        </Button>
        <Button @click="router.push('/sales/contracts')" variant="outline"
          class="w-full h-9 justify-start gap-2.5 text-sm border-black/12 text-black/65 hover:text-black">
          <FileText class="w-4 h-4" /> View My Contracts
        </Button>
      </div>
    </div>

  </div>
</template>

<style scoped>
.chart-hover-bars :deep(rect) {
  cursor: pointer;
  transition: opacity 0.15s ease;
}
.chart-hover-bars :deep(rect:hover) {
  opacity: 0.82;
}
</style>
