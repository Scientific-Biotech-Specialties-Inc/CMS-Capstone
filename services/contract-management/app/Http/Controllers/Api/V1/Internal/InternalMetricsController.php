<?php

namespace App\Http\Controllers\Api\V1\Internal;

use App\Http\Controllers\Controller;
use App\Models\ApprovalTask;
use App\Models\Contract;
use App\Models\ContractApproval;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Internal, X-Internal-Secret-authenticated metrics snapshot used by
 * analytics-service's descriptive/diagnostic aggregation (Feature 4). Read
 * only — never exposed to end users directly, and no PII beyond aggregate
 * counts is returned.
 */
class InternalMetricsController extends Controller
{
    public function contracts(Request $request)
    {
        $total = Contract::count();

        $byStatus = DB::table('contracts')
            ->join('contract_approval_statuses', 'contracts.approval_status_id', '=', 'contract_approval_statuses.approval_status_id')
            ->select('contract_approval_statuses.status_name', DB::raw('count(*) as count'))
            ->groupBy('contract_approval_statuses.status_name')
            ->pluck('count', 'status_name');

        $byCategory = DB::table('contracts')
            ->join('contract_categories', 'contracts.category_id', '=', 'contract_categories.category_id')
            ->select('contract_categories.category_name', DB::raw('count(*) as count'))
            ->groupBy('contract_categories.category_name')
            ->pluck('count', 'category_name');

        $byRegion = DB::table('contracts')
            ->join('contract_regions', 'contracts.region_id', '=', 'contract_regions.region_id')
            ->select('contract_regions.region_name', DB::raw('count(*) as count'))
            ->groupBy('contract_regions.region_name')
            ->pluck('count', 'region_name');

        $today = now()->toDateString();
        $in30Days = now()->addDays(30)->toDateString();

        $expiringSoon = Contract::dateMonitored()
            ->whereBetween('end_date', [$today, $in30Days])
            ->count();

        $expired = Contract::dateMonitored()
            ->where('end_date', '<', $today)
            ->count();

        // Renewal pipeline: contracts expiring within the next 90 days, bucketed by month.
        $renewalPipeline = Contract::dateMonitored()
            ->whereBetween('end_date', [$today, now()->addDays(90)->toDateString()])
            ->get(['end_date'])
            ->groupBy(fn ($c) => $c->end_date->format('Y-m'))
            ->map->count();

        // Legacy approvals use their last update as the historical proxy.
        $avgApprovalHours = Contract::where('approval_status_id', 2)
            ->get(['created_at', 'updated_at', 'internal_approved_at'])
            ->map(fn ($c) => $c->created_at?->diffInHours($c->internal_approved_at ?? $c->updated_at))
            ->filter(fn ($h) => $h !== null)
            ->average();

        $decidedCount = ($byStatus['Approved'] ?? 0) + ($byStatus['Rejected'] ?? 0);
        $rejectionRatePct = $decidedCount > 0
            ? round((($byStatus['Rejected'] ?? 0) / $decidedCount) * 100, 1)
            : 0.0;

        $stuckTasksByRole = ApprovalTask::with('step.workflowStepRoles')
            ->whereIn('status', ['on_hold', 'pending'])
            ->whereHas('instance', fn ($q) => $q->where('status', 'in_progress'))
            ->where(function ($q) {
                $q->where('status', 'on_hold')
                    ->orWhereNotNull('escalated_at')
                    ->orWhere('created_at', '<=', now()->subHours(48));
            })
            ->get()
            ->groupBy(function (ApprovalTask $t) {
                return $t->step?->workflowStepRoles
                    ?->firstWhere('auth_role_id', $t->auth_role_id)
                    ?->role_name_snapshot ?? "Role #{$t->auth_role_id}";
            })
            ->map(function ($tasks, $roleName) {
                return [
                    'role_name'       => (string) $roleName,
                    'total_stuck'     => $tasks->count(),
                    'on_hold_count'   => $tasks->where('status', 'on_hold')->count(),
                    'escalated_count' => $tasks->whereNotNull('escalated_at')->count(),
                    'avg_wait_hours'  => round((float) $tasks->avg(fn ($t) => $t->created_at?->diffInHours(now()) ?? 0), 1),
                ];
            })
            ->sortByDesc('total_stuck')
            ->values()
            ->all();

        return response()->json([
            'total_contracts'   => $total,
            'by_status'         => $byStatus,
            'by_category'       => $byCategory,
            'by_region'         => $byRegion,
            'expiring_soon_30d' => $expiringSoon,
            'expired'           => $expired,
            'renewal_pipeline_by_month' => $renewalPipeline,
            'avg_approval_time_hours'   => $avgApprovalHours !== null ? round($avgApprovalHours, 2) : null,
            'rejection_rate_pct'        => $rejectionRatePct,
            'stuck_tasks_by_role'       => $stuckTasksByRole,
            'high_risk_approvals_pending'   => ContractApproval::whereNull('decision')->count(),
            'high_risk_approvals_escalated' => ContractApproval::whereNotNull('escalated_at')->count(),
        ]);
    }

    /**
     * Sanitized category exemplars from recent approved contracts for cross-referencing
     * during AI contract drafting (zero partner contact PII returned).
     */
    public function categoryExemplars(Request $request)
    {
        $categoryName = trim((string) $request->query('category', ''));
        if ($categoryName === '') {
            return response()->json(['data' => ['count' => 0, 'typical_duration_days' => null, 'common_regions' => [], 'exemplars' => []]]);
        }

        $contracts = Contract::with(['category', 'region', 'approvalStatus'])
            ->whereHas('category', fn ($q) => $q->whereRaw('LOWER(category_name) = ?', [strtolower($categoryName)]))
            ->whereHas('approvalStatus', fn ($q) => $q->where('status_name', 'Approved'))
            ->orderByDesc('contract_id')
            ->limit(5)
            ->get();

        $durations = $contracts
            ->map(fn ($c) => $c->start_date && $c->end_date ? $c->start_date->diffInDays($c->end_date) : null)
            ->filter(fn ($d) => $d !== null && $d > 0);

        $commonRegions = $contracts
            ->map(fn ($c) => $c->region?->region_name)
            ->filter()
            ->countBy()
            ->sortDesc()
            ->keys()
            ->values()
            ->all();

        $exemplars = $contracts->map(fn (Contract $c) => [
            'contract_code' => $c->contract_code ?? "CNT-{$c->contract_id}",
            'category'      => $c->category?->category_name,
            'region'        => $c->region?->region_name,
            'sbu_number'    => $c->sbu_number,
            'description'   => mb_substr((string) ($c->description ?? ''), 0, 240),
            'duration_days' => $c->start_date && $c->end_date ? $c->start_date->diffInDays($c->end_date) : null,
        ])->values()->all();

        return response()->json([
            'data' => [
                'count'                 => count($exemplars),
                'typical_duration_days' => $durations->isNotEmpty() ? (int) round($durations->avg()) : null,
                'common_regions'        => $commonRegions,
                'exemplars'             => $exemplars,
            ],
        ]);
    }

    /**
     * Diagnostic support: contract counts grouped by category+region for a
     * given date range, used by analytics-service's root-cause breakdown
     * (e.g. "which segment drove this period's risk-flag rate increase").
     */
    public function contractsBySegment(Request $request)
    {
        $from = $request->query('from');
        $to   = $request->query('to');

        $query = DB::table('contracts')
            ->join('contract_categories', 'contracts.category_id', '=', 'contract_categories.category_id')
            ->join('contract_regions', 'contracts.region_id', '=', 'contract_regions.region_id')
            ->select(
                'contract_categories.category_name',
                'contract_regions.region_name',
                DB::raw('count(*) as count')
            )
            ->groupBy('contract_categories.category_name', 'contract_regions.region_name');

        if ($from) {
            $query->where('contracts.created_at', '>=', $from);
        }
        if ($to) {
            $query->where('contracts.created_at', '<=', $to);
        }

        return response()->json(['data' => $query->get()]);
    }
}
