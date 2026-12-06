<?php

namespace App\Services;

use App\Models\AggregatedMetric;
use App\Models\DiagnosticInsight;
use App\Services\Gemini\GeminiClient;
use Illuminate\Support\Carbon;

/**
 * Feature 4: Diagnostic analytics (the "why" layer).
 *
 * Computes deterministic period-over-period comparisons plus ranked root-cause
 * drivers and actionable recommendations across 4 dimensions:
 *   1. risk_flag_rate
 *   2. approval_sla_bottleneck
 *   3. playbook_deviation_drivers
 *   4. expiry_and_renewal_health
 */
class DiagnosticAnalysisService
{
    public function __construct(protected GeminiClient $gemini, protected MetricsClient $metricsClient)
    {
    }

    public function runAll(): array
    {
        $insights = [
            $this->analyzeRiskFlagRate(),
            $this->analyzeApprovalSlaBottleneck(),
            $this->analyzePlaybookDeviationDrivers(),
            $this->analyzeExpiryAndRenewalHealth(),
        ];

        return array_values(array_filter($insights));
    }

    protected function analyzeRiskFlagRate(): ?DiagnosticInsight
    {
        $periodEnd = Carbon::today();
        $periodStart = $periodEnd->copy()->subDays(30);
        $priorStart = $periodStart->copy()->subDays(30);

        $current = $this->latestMetricValue('avg_risk_score', $periodStart, $periodEnd);
        $prior = $this->latestMetricValue('avg_risk_score', $priorStart, $periodStart);

        if ($current === null) {
            return null;
        }

        $delta = $prior !== null ? round($current - $prior, 2) : null;
        $segmentResp = $this->metricsClient->contractsBySegment();
        $segments = collect($segmentResp['data'] ?? [])
            ->sortByDesc('count')
            ->values()
            ->all();

        $rootCauses = [];
        $recommendedActions = [];

        if (!empty($segments)) {
            $top = $segments[0];
            $rootCauses[] = sprintf(
                'Highest contract concentration is in %s (%s) with %d contract(s).',
                $top['category_name'] ?? 'Unknown Category',
                $top['region_name'] ?? 'Unknown Region',
                (int) ($top['count'] ?? 0)
            );
        }
        if ($delta !== null && $delta > 0.25) {
            $rootCauses[] = sprintf('Average risk score worsened by +%.2f points vs. prior 30 days.', $delta);
            $recommendedActions[] = 'Review high-volume segment templates against updated SBSI Playbook clauses.';
        } else {
            $recommendedActions[] = 'Maintain pre-submission AI Risk Scan coverage on newly drafted contracts.';
        }

        $chartData = array_slice(array_map(fn ($s) => [
            'label' => ($s['category_name'] ?? 'Other') . ' · ' . ($s['region_name'] ?? 'All'),
            'value' => (int) ($s['count'] ?? 0),
        ], $segments), 0, 8);

        $findingSummary = [
            'metric'              => 'avg_risk_score',
            'current_period_avg'  => $current,
            'prior_period_avg'    => $prior,
            'delta'               => $delta,
            'trend'               => $delta === null ? 'unknown' : ($delta > 0 ? 'worsening' : ($delta < 0 ? 'improving' : 'stable')),
            'severity'            => $current >= 7.0 || ($delta !== null && $delta > 0.5) ? 'high' : ($current >= 4.0 ? 'medium' : 'low'),
            'segment_breakdown'   => $segments,
            'chart_data'          => $chartData,
            'root_causes'         => $rootCauses,
            'recommended_actions' => $recommendedActions,
        ];

        $narrative = $this->gemini->generateText(
            'You are a data analyst assistant. Given a period comparison of contract risk scores, '
                . 'top category-region volume segments, and root causes, write ONE concise paragraph (2-3 sentences) '
                . 'explaining why the metric moved and what to prioritize. Do not invent numbers.',
            json_encode($findingSummary)
        );

        return DiagnosticInsight::create([
            'metric_type'     => 'risk_flag_rate',
            'period_start'    => $periodStart->toDateString(),
            'period_end'      => $periodEnd->toDateString(),
            'finding_summary' => $findingSummary,
            'ai_narrative'    => $narrative,
            'generated_at'    => now(),
        ]);
    }

    protected function analyzeApprovalSlaBottleneck(): ?DiagnosticInsight
    {
        $periodEnd = Carbon::today();
        $periodStart = $periodEnd->copy()->subDays(30);
        $priorStart = $periodStart->copy()->subDays(30);

        $current = $this->latestMetricValue('contracts_avg_approval_hours', $periodStart, $periodEnd);
        $prior = $this->latestMetricValue('contracts_avg_approval_hours', $priorStart, $periodStart);

        if ($current === null) {
            return null;
        }

        $delta = $prior !== null ? round($current - $prior, 2) : null;
        $pendingHighRisk = $this->latestMetricValue('high_risk_approvals_pending', $periodStart, $periodEnd);
        $escalated = $this->latestMetricValue('high_risk_approvals_escalated', $periodStart, $periodEnd);
        $escalatedRow = $this->latestMetricRow('high_risk_approvals_escalated', $periodStart, $periodEnd);
        $meta = (array) ($escalatedRow?->metadata ?? []);
        $stuckByRole = (array) ($meta['stuck_tasks_by_role'] ?? []);
        $rejectionRate = $meta['rejection_rate_pct'] ?? null;

        $rootCauses = [];
        $recommendedActions = [];

        if (!empty($stuckByRole)) {
            $topRole = $stuckByRole[0];
            $rootCauses[] = sprintf(
                'Role "%s" holds %d stuck task(s) (avg wait %.1fh, %d on hold).',
                $topRole['role_name'] ?? 'Approver',
                (int) ($topRole['total_stuck'] ?? 0),
                (float) ($topRole['avg_wait_hours'] ?? 0),
                (int) ($topRole['on_hold_count'] ?? 0)
            );
            $recommendedActions[] = sprintf('Assign a proxy delegate or Role Fallback rule for "%s".', $topRole['role_name'] ?? 'Approver');
        }
        if ($rejectionRate !== null && (float) $rejectionRate > 15.0) {
            $rootCauses[] = sprintf('Rejection rework rate is %.1f%%, adding repeat approval cycles.', (float) $rejectionRate);
            $recommendedActions[] = 'Ensure submitters complete playbook alignment checks before routing.';
        }
        if (empty($recommendedActions)) {
            $recommendedActions[] = 'Approval queues are moving steadily; monitor escalations >48h.';
        }

        $chartData = array_map(fn ($r) => [
            'label' => (string) ($r['role_name'] ?? 'Role'),
            'value' => (int) ($r['total_stuck'] ?? 0),
        ], array_slice($stuckByRole, 0, 8));

        $findingSummary = [
            'metric'                        => 'contracts_avg_approval_hours',
            'current_period_avg_hours'      => $current,
            'prior_period_avg_hours'        => $prior,
            'delta_hours'                   => $delta,
            'trend'                         => $delta === null ? 'unknown' : ($delta > 0 ? 'slower' : ($delta < 0 ? 'faster' : 'stable')),
            'severity'                      => $current >= 48.0 || !empty($stuckByRole) ? 'high' : ($current >= 24.0 ? 'medium' : 'low'),
            'high_risk_approvals_pending'   => $pendingHighRisk,
            'high_risk_approvals_escalated' => $escalated,
            'rejection_rate_pct'            => $rejectionRate,
            'stuck_tasks_by_role'           => $stuckByRole,
            'chart_data'                    => $chartData,
            'root_causes'                   => $rootCauses,
            'recommended_actions'           => $recommendedActions,
        ];

        $narrative = $this->gemini->generateText(
            'You are a workflow bottleneck analyst. Given approval turnaround hours, stuck tasks per role, '
                . 'and rejection rework rates, write ONE concise paragraph (2-3 sentences) identifying the bottleneck '
                . 'and recommended operational fix. Never invent numbers.',
            json_encode($findingSummary)
        );

        return DiagnosticInsight::create([
            'metric_type'     => 'approval_sla_bottleneck',
            'period_start'    => $periodStart->toDateString(),
            'period_end'      => $periodEnd->toDateString(),
            'finding_summary' => $findingSummary,
            'ai_narrative'    => $narrative,
            'generated_at'    => now(),
        ]);
    }

    protected function analyzePlaybookDeviationDrivers(): ?DiagnosticInsight
    {
        $periodEnd = Carbon::today();
        $periodStart = $periodEnd->copy()->subDays(30);
        $avgRiskRow = $this->latestMetricRow('avg_risk_score', $periodStart, $periodEnd);
        if (!$avgRiskRow) {
            return null;
        }

        $meta = (array) ($avgRiskRow->metadata ?? []);
        $citedClauses = (array) ($meta['most_cited_playbook_clauses'] ?? []);
        $bySeverity = (array) ($meta['findings_by_severity'] ?? []);
        $totalFindings = array_sum(array_map('intval', $bySeverity));

        if (empty($citedClauses) && $totalFindings === 0) {
            return null;
        }

        $rootCauses = [];
        $recommendedActions = [];

        if (!empty($citedClauses)) {
            $topClause = $citedClauses[0];
            $code = $topClause['clause_code'] ?? ('Clause #' . ($topClause['playbook_clause_id'] ?? '?'));
            $title = $topClause['title'] ?? 'Standard Clause';
            $count = (int) ($topClause['count'] ?? 0);
            $rootCauses[] = "Most frequently violated clause: {$code} ({$title}) — flagged {$count} time(s).";
            $recommendedActions[] = "Update default contract templates for {$code} or review standard wording in System Config → AI Playbook Clauses.";
        }
        if ((int) ($bySeverity['high'] ?? 0) > 0) {
            $rootCauses[] = sprintf('%d High-severity deviation(s) detected in recent contract scans.', (int) $bySeverity['high']);
        }

        $chartData = array_map(fn ($c) => [
            'label' => (string) ($c['clause_code'] ?? ('Clause #' . ($c['playbook_clause_id'] ?? '?'))),
            'value' => (int) ($c['count'] ?? 0),
        ], array_slice($citedClauses, 0, 8));

        $findingSummary = [
            'metric'              => 'playbook_deviation_drivers',
            'current_period_avg'  => $totalFindings > 0 ? (float) $totalFindings : (float) count($citedClauses),
            'trend'               => (int) ($bySeverity['high'] ?? 0) > 2 ? 'worsening' : 'stable',
            'severity'            => (int) ($bySeverity['high'] ?? 0) > 0 ? 'high' : 'medium',
            'findings_by_severity' => $bySeverity,
            'cited_clauses'       => $citedClauses,
            'chart_data'          => $chartData,
            'root_causes'         => $rootCauses,
            'recommended_actions' => $recommendedActions,
        ];

        $narrative = $this->gemini->generateText(
            'You are a legal compliance analyst. Given the top violated corporate playbook clauses '
                . 'and severity counts, write ONE concise paragraph (2-3 sentences) highlighting the leading compliance '
                . 'gap and template remediation step. Do not invent numbers.',
            json_encode($findingSummary)
        );

        return DiagnosticInsight::create([
            'metric_type'     => 'playbook_deviation_drivers',
            'period_start'    => $periodStart->toDateString(),
            'period_end'      => $periodEnd->toDateString(),
            'finding_summary' => $findingSummary,
            'ai_narrative'    => $narrative,
            'generated_at'    => now(),
        ]);
    }

    protected function analyzeExpiryAndRenewalHealth(): ?DiagnosticInsight
    {
        $periodEnd = Carbon::today();
        $periodStart = $periodEnd->copy()->subDays(30);

        $expiring30 = $this->latestMetricValue('contracts_expiring_soon_30d', $periodStart, $periodEnd);
        $expired = $this->latestMetricValue('contracts_expired', $periodStart, $periodEnd);
        $emailSuccess = $this->latestMetricValue('email_success_rate_pct', $periodStart, $periodEnd);

        if ($expiring30 === null && $expired === null && $emailSuccess === null) {
            return null;
        }

        $rootCauses = [];
        $recommendedActions = [];

        if ($expiring30 !== null && $expiring30 > 0) {
            $rootCauses[] = sprintf('%d active contract(s) expire within the next 30 days.', (int) $expiring30);
            $recommendedActions[] = 'Trigger amendment or renewal drafting at least 30 days ahead of end_date.';
        }
        if ($expired !== null && $expired > 0) {
            $rootCauses[] = sprintf('%d contract(s) remain marked expired without completed renewal.', (int) $expired);
        }
        if ($emailSuccess !== null && $emailSuccess < 95.0) {
            $rootCauses[] = sprintf('Outbound alert email delivery rate dropped to %.1f%%.', $emailSuccess);
            $recommendedActions[] = 'Inspect Notification Email Logs for bounce or SMTP queue failures.';
        }

        $chartData = [
            ['label' => 'Expiring <=30d', 'value' => (int) ($expiring30 ?? 0)],
            ['label' => 'Expired', 'value' => (int) ($expired ?? 0)],
        ];

        $findingSummary = [
            'metric'                 => 'expiry_and_renewal_health',
            'current_period_avg'     => (float) ($expiring30 ?? 0),
            'expiring_soon_30d'      => (int) ($expiring30 ?? 0),
            'expired_count'          => (int) ($expired ?? 0),
            'email_success_rate_pct' => $emailSuccess,
            'trend'                  => ((int) ($expired ?? 0) > 2 || ($emailSuccess !== null && $emailSuccess < 90)) ? 'worsening' : 'stable',
            'severity'               => ((int) ($expiring30 ?? 0) >= 5 || (int) ($expired ?? 0) >= 3) ? 'high' : 'low',
            'chart_data'             => $chartData,
            'root_causes'            => $rootCauses,
            'recommended_actions'    => $recommendedActions ?: ['Renewal pipeline and alert delivery are healthy.'],
        ];

        $narrative = $this->gemini->generateText(
            'You are a contract lifecycle analyst. Given upcoming 30-day expirations, expired count, and email delivery rate, '
                . 'write ONE concise paragraph (2-3 sentences) summarizing renewal exposure. Do not invent numbers.',
            json_encode($findingSummary)
        );

        return DiagnosticInsight::create([
            'metric_type'     => 'expiry_and_renewal_health',
            'period_start'    => $periodStart->toDateString(),
            'period_end'      => $periodEnd->toDateString(),
            'finding_summary' => $findingSummary,
            'ai_narrative'    => $narrative,
            'generated_at'    => now(),
        ]);
    }

    protected function latestMetricValue(string $metricType, Carbon $start, Carbon $end): ?float
    {
        $value = $this->latestMetricRow($metricType, $start, $end)?->metric_value;
        return $value !== null ? (float) $value : null;
    }

    protected function latestMetricRow(string $metricType, Carbon $start, Carbon $end): ?AggregatedMetric
    {
        return AggregatedMetric::where('metric_type', $metricType)
            ->whereDate('metric_date', '>=', $start->toDateString())
            ->whereDate('metric_date', '<=', $end->toDateString())
            ->orderByDesc('metric_date')
            ->first();
    }
}
