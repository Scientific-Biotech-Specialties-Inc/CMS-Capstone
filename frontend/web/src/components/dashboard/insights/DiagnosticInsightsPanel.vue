<script setup lang="ts">
import { computed } from 'vue'
import { Sparkles, TrendingUp, TrendingDown, Minus, AlertCircle, ShieldAlert, Clock, BookOpen, CalendarClock, CheckCircle2 } from 'lucide-vue-next'
import type { DiagnosticInsight } from '@/types/analytics'
import { diagnosticLabels } from '@/types/analytics'
import DiagnosticSegmentChart from './DiagnosticSegmentChart.vue'

const props = defineProps<{
  insights: DiagnosticInsight[]
}>()

function trendMeta(metricType: string, trend: string, severity?: string) {
  const isSla = metricType === 'approval_sla_bottleneck'
  switch (trend) {
    case 'worsening':
    case 'slower':
      return {
        icon: TrendingUp,
        badgeBg: 'bg-red-100 text-red-800',
        label: isSla ? 'SLA Slowing Down' : 'Needs Attention',
        desc: isSla
          ? 'Contract approval workflow is taking longer or holding more tasks than normal.'
          : 'Metric risk exposure increased compared to baseline thresholds.',
      }
    case 'improving':
    case 'faster':
      return {
        icon: TrendingDown,
        badgeBg: 'bg-emerald-100 text-emerald-800',
        label: isSla ? 'SLA Speed Improving' : 'Improving',
        desc: isSla
          ? 'Contract approvals are being processed faster than the prior period.'
          : 'Risk levels are improving compared to the prior period.',
      }
    case 'stable':
      return {
        icon: Minus,
        badgeBg: severity === 'high' ? 'bg-amber-100 text-amber-800' : 'bg-slate-100 text-slate-800',
        label: severity === 'high' ? 'Action Advised' : 'Stable',
        desc: 'Period drivers and root-cause breakdowns have been updated.',
      }
    default:
      return {
        icon: AlertCircle,
        badgeBg: 'bg-slate-100 text-slate-700',
        label: 'Baseline Data',
        desc: 'Collecting period comparison metrics.',
      }
  }
}

function metricIcon(metricType: string) {
  if (metricType === 'approval_sla_bottleneck') return Clock
  if (metricType === 'playbook_deviation_drivers') return BookOpen
  if (metricType === 'expiry_and_renewal_health') return CalendarClock
  return ShieldAlert
}

function formatNum(v: number | null | undefined, metricType: string): string {
  if (v === null || v === undefined) return '—'
  if (metricType === 'approval_sla_bottleneck') return `${Number(v).toFixed(1)} hrs`
  if (metricType === 'playbook_deviation_drivers' || metricType === 'expiry_and_renewal_health') return `${Math.round(Number(v))}`
  return `${Number(v).toFixed(2)}`
}

function deltaText(insight: DiagnosticInsight): { text: string; positive: boolean | null } {
  const s = insight.findingSummary ?? {}
  const delta = s.delta ?? s.delta_hours ?? null
  if (delta === null || delta === undefined) {
    if (s.rejection_rate_pct !== undefined && s.rejection_rate_pct !== null) {
      return { text: `Rejection rate: ${Number(s.rejection_rate_pct).toFixed(1)}%`, positive: Number(s.rejection_rate_pct) < 10 }
    }
    if (s.email_success_rate_pct !== undefined && s.email_success_rate_pct !== null) {
      return { text: `Email delivery: ${Number(s.email_success_rate_pct).toFixed(1)}%`, positive: Number(s.email_success_rate_pct) >= 95 }
    }
    return { text: 'Current period snapshot', positive: null }
  }

  const num = Number(delta)
  const sign = num > 0 ? '+' : ''
  const unit = insight.metricType === 'approval_sla_bottleneck' ? 'hrs' : 'pts'
  return {
    text: `${sign}${num.toFixed(2)} ${unit} vs. prior period`,
    positive: num < 0,
  }
}

const cards = computed(() => props.insights.map((insight) => {
  const s = insight.findingSummary ?? {}
  const trend = trendMeta(insight.metricType, s.trend ?? 'unknown', s.severity)
  const current = s.current_period_avg ?? s.current_period_avg_hours ?? null
  const prior = s.prior_period_avg ?? s.prior_period_avg_hours ?? s.expired_count ?? null
  const delta = deltaText(insight)
  const rootCauses: string[] = Array.isArray(s.root_causes) ? s.root_causes : []
  const recommendedActions: string[] = Array.isArray(s.recommended_actions) ? s.recommended_actions : []

  return {
    insight,
    trend,
    current,
    prior,
    delta,
    rootCauses,
    recommendedActions,
  }
}))
</script>

<template>
  <div class="space-y-6">
    <div v-if="cards.length === 0" class="bg-white rounded-xl border border-black/8 shadow-sm p-12 text-center">
      <Sparkles class="w-8 h-8 mx-auto text-black/20 mb-3" />
      <p class="text-sm font-semibold text-black/60">No Diagnostic Insights Available</p>
      <p class="text-xs text-black/40 mt-1">Click "Refresh Analytics" above to run the latest diagnostic pipeline pass.</p>
    </div>

    <div v-for="card in cards" :key="card.insight.metricType" class="bg-white rounded-xl border border-black/8 shadow-sm overflow-visible">
      <div class="px-6 py-4 border-b border-black/6 flex items-center justify-between gap-4 flex-wrap bg-slate-50/50 rounded-t-xl">
        <div class="flex items-center gap-3">
          <div class="p-2 rounded-lg bg-white border border-black/8 shadow-xs">
            <component :is="metricIcon(card.insight.metricType)" class="w-5 h-5 text-brand-navy" />
          </div>
          <div>
            <h3 class="text-base font-bold text-black">
              {{ diagnosticLabels[card.insight.metricType] ?? card.insight.metricType }}
            </h3>
            <p class="text-xs text-black/40">
              Analysis window: {{ card.insight.periodStart }} to {{ card.insight.periodEnd }}
            </p>
          </div>
        </div>

        <span class="inline-flex items-center gap-1.5 text-xs font-bold px-3 py-1.5 rounded-full" :class="card.trend.badgeBg">
          <component :is="card.trend.icon" class="w-3.5 h-3.5" />
          {{ card.trend.label }}
        </span>
      </div>

      <div class="p-6 space-y-5">
        <div v-if="card.insight.aiNarrative" class="bg-brand-navy/5 border border-brand-navy/15 rounded-xl p-4 flex items-start gap-3">
          <div class="p-1.5 bg-brand-navy text-white rounded-lg shrink-0 mt-0.5">
            <Sparkles class="w-4 h-4" />
          </div>
          <div>
            <p class="text-xs font-bold uppercase tracking-wider text-brand-navy mb-1">AI Root-Cause Diagnosis</p>
            <p class="text-sm text-black/80 leading-relaxed font-normal">
              {{ card.insight.aiNarrative }}
            </p>
          </div>
        </div>

        <div class="grid grid-cols-1 lg:grid-cols-2 gap-4" v-if="card.rootCauses.length || card.recommendedActions.length">
          <div v-if="card.rootCauses.length" class="rounded-xl border border-amber-200/70 bg-amber-50/50 p-4 space-y-2">
            <p class="text-xs font-bold uppercase tracking-wider text-amber-800">Identified Drivers</p>
            <ul class="space-y-1.5 text-xs text-slate-700 list-disc pl-4">
              <li v-for="cause in card.rootCauses" :key="cause">{{ cause }}</li>
            </ul>
          </div>
          <div v-if="card.recommendedActions.length" class="rounded-xl border border-emerald-200/70 bg-emerald-50/50 p-4 space-y-2">
            <p class="text-xs font-bold uppercase tracking-wider text-emerald-800 flex items-center gap-1.5">
              <CheckCircle2 class="w-3.5 h-3.5" /> Recommended Actions
            </p>
            <ul class="space-y-1.5 text-xs text-slate-700 list-disc pl-4">
              <li v-for="act in card.recommendedActions" :key="act">{{ act }}</li>
            </ul>
          </div>
        </div>

        <div class="bg-black/2 rounded-xl border border-black/6 p-4">
          <p class="text-xs font-bold uppercase tracking-wider text-black/40 mb-3">Key Period Metrics</p>
          <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <div class="bg-white rounded-lg border border-black/8 p-3 shadow-xs">
              <span class="text-xs text-black/45 font-medium">Current Period</span>
              <p class="text-xl font-extrabold text-black mt-1">
                {{ formatNum(card.current, card.insight.metricType) }}
              </p>
            </div>
            <div class="bg-white rounded-lg border border-black/8 p-3 shadow-xs">
              <span class="text-xs text-black/45 font-medium">
                {{ card.insight.metricType === 'expiry_and_renewal_health' ? 'Already Expired' : 'Prior Period' }}
              </span>
              <p class="text-xl font-extrabold text-black/60 mt-1">
                {{ formatNum(card.prior, card.insight.metricType) }}
              </p>
            </div>
            <div class="bg-white rounded-lg border border-black/8 p-3 shadow-xs">
              <span class="text-xs text-black/45 font-medium">Diagnostic Signal</span>
              <p
                class="text-sm font-bold mt-1.5 flex items-center gap-1"
                :class="card.delta.positive === true ? 'text-emerald-600' : card.delta.positive === false ? 'text-red-600' : 'text-black/60'"
              >
                {{ card.delta.text }}
              </p>
            </div>
          </div>
        </div>

        <DiagnosticSegmentChart :insight="card.insight" />
      </div>
    </div>
  </div>
</template>
