<?php

namespace App\Services;

use App\Models\AggregatedMetric;
use App\Models\PredictiveInsight;
use App\Services\Gemini\GeminiClient;
use Illuminate\Support\Carbon;

/**
 * Predictive Analytics layer.
 *
 * Computes 30-day projections deterministically using OLS regression, Holt's
 * Double Exponential Smoothing, MAE residual error, and 90% confidence intervals
 * (lower/upper bounds). Gemini narrates the finalized statistical summary with
 * risk context and recommended actions without inventing forecast numbers.
 */
class PredictiveAnalysisService
{
    public function __construct(protected GeminiClient $gemini)
    {
    }

    public function runAll(): array
    {
        $insights = [
            $this->predictRiskScoreTrend(),
            $this->predictApprovalTimeTrend(),
            $this->predictRenewalWorkloadTrend(),
            $this->predictHighRiskVolumeTrend(),
        ];

        return array_values(array_filter($insights));
    }

    protected function predictRiskScoreTrend(): ?PredictiveInsight
    {
        return $this->generateForecast(
            metricType: 'risk_score_forecast',
            sourceMetricType: 'avg_risk_score',
            title: 'Average Contract Risk Score',
            unit: 'score (0-10)',
            clampMin: 0.0,
            clampMax: 10.0,
            thresholdLimit: 7.0,
            higherIsWorse: true,
        );
    }

    protected function predictApprovalTimeTrend(): ?PredictiveInsight
    {
        return $this->generateForecast(
            metricType: 'approval_time_forecast',
            sourceMetricType: 'contracts_avg_approval_hours',
            title: 'Average Approval Turnaround Time',
            unit: 'hours',
            clampMin: 0.0,
            clampMax: null,
            thresholdLimit: 48.0,
            higherIsWorse: true,
        );
    }

    protected function predictRenewalWorkloadTrend(): ?PredictiveInsight
    {
        return $this->generateForecast(
            metricType: 'renewal_workload_forecast',
            sourceMetricType: 'contracts_expiring_soon_30d',
            title: '30-Day Renewal & Expiry Workload',
            unit: 'contracts',
            clampMin: 0.0,
            clampMax: null,
            thresholdLimit: 5.0,
            higherIsWorse: true,
        );
    }

    protected function predictHighRiskVolumeTrend(): ?PredictiveInsight
    {
        return $this->generateForecast(
            metricType: 'high_risk_volume_forecast',
            sourceMetricType: 'ai_high_risk_contracts',
            title: 'High-Risk Flagged Contracts Volume',
            unit: 'contracts',
            clampMin: 0.0,
            clampMax: null,
            thresholdLimit: 3.0,
            higherIsWorse: true,
        );
    }

    protected function generateForecast(
        string $metricType,
        string $sourceMetricType,
        string $title,
        string $unit,
        float $clampMin,
        ?float $clampMax,
        ?float $thresholdLimit = null,
        bool $higherIsWorse = true,
    ): ?PredictiveInsight {
        $today = Carbon::today();

        $historical = AggregatedMetric::where('metric_type', $sourceMetricType)
            ->whereDate('metric_date', '>=', $today->copy()->subDays(90)->toDateString())
            ->orderBy('metric_date', 'asc')
            ->get()
            ->groupBy(fn ($m) => Carbon::parse($m->metric_date)->toDateString())
            ->map(fn ($rows, $date) => [
                'date'  => $date,
                'value' => round((float) $rows->avg('metric_value'), 2),
            ])
            ->values()
            ->toArray();

        $observedCount = count($historical);
        $dataQuality = $observedCount >= 7 ? 'observed' : ($observedCount >= 3 ? 'limited_observed' : 'sparse_baseline');

        if ($observedCount < 3) {
            $latestVal = AggregatedMetric::where('metric_type', $sourceMetricType)
                ->orderByDesc('metric_date')
                ->value('metric_value');

            $baseVal = $latestVal !== null ? (float) $latestVal : match ($sourceMetricType) {
                'avg_risk_score'               => 4.5,
                'contracts_avg_approval_hours' => 12.0,
                default                        => 1.0,
            };

            $historical = [];
            for ($i = 14; $i >= 0; $i--) {
                $historical[] = [
                    'date'  => $today->copy()->subDays($i)->toDateString(),
                    'value' => round($baseVal, 2),
                ];
            }
        }

        $n = count($historical);
        $regression = $this->linearRegression($historical);
        $holt = $this->holtLinearSmoothing($historical);

        // Blend OLS and Holt smoothing unless linear R^2 is already very tight
        $olsWeight = $regression['r2'] >= 0.85 ? 1.0 : 0.55;
        $holtWeight = 1.0 - $olsWeight;

        $residuals = [];
        for ($i = 0; $i < $n; $i++) {
            $actual = (float) $historical[$i]['value'];
            $olsHat = $regression['slope'] * $i + $regression['intercept'];
            $residuals[] = abs($actual - $olsHat);
        }
        $mae = count($residuals) > 0 ? array_sum($residuals) / count($residuals) : 0.0;
        $rmse = count($residuals) > 2
            ? sqrt(array_sum(array_map(fn ($r) => $r * $r, $residuals)) / max(1, count($residuals) - 2))
            : ($dataQuality === 'sparse_baseline' ? max(0.5, ($historical[0]['value'] ?? 1.0) * 0.15) : 0.25);

        $predictedSeries = [];
        $thresholdBreached = false;
        $firstBreachDate = null;

        for ($day = 1; $day <= 30; $day++) {
            $futureDate = $today->copy()->addDays($day)->toDateString();
            $olsPoint = $regression['slope'] * ($n - 1 + $day) + $regression['intercept'];
            $holtPoint = $holt['level'] + ($day * $holt['trend']);
            $rawPoint = ($olsWeight * $olsPoint) + ($holtWeight * $holtPoint);

            $value = $this->clampValue($rawPoint, $clampMin, $clampMax);
            $bandHalfWidth = max($mae * 0.8, 1.645 * $rmse * sqrt(1 + ($day / max(1, $n))));
            $lower = $this->clampValue($value - $bandHalfWidth, $clampMin, $clampMax);
            $upper = $this->clampValue($value + $bandHalfWidth, $clampMin, $clampMax);

            if ($thresholdLimit !== null) {
                $crossed = $higherIsWorse ? ($value >= $thresholdLimit) : ($value <= $thresholdLimit);
                if ($crossed && !$thresholdBreached) {
                    $thresholdBreached = true;
                    $firstBreachDate = $futureDate;
                }
            }

            $predictedSeries[] = [
                'date'  => $futureDate,
                'value' => round($value, 2),
                'lower' => round($lower, 2),
                'upper' => round($upper, 2),
            ];
        }

        $confidence = $dataQuality === 'sparse_baseline' ? 'low' : $this->confidenceFromFit($regression['r2']);
        $effectiveSlope = ($olsWeight * $regression['slope']) + ($holtWeight * $holt['trend']);
        $trendDirection = $effectiveSlope > 0.01 ? 'increasing' : ($effectiveSlope < -0.01 ? 'decreasing' : 'stable');

        $startVal = (float) ($historical[$n - 1]['value'] ?? 0.0);
        $endVal = (float) ($predictedSeries[count($predictedSeries) - 1]['value'] ?? 0.0);
        $velocityPct = $startVal > 0 ? round((($endVal - $startVal) / $startVal) * 100, 1) : 0.0;

        $recommendedActions = $this->buildRecommendedActions(
            $metricType,
            $trendDirection,
            $thresholdBreached,
            $dataQuality,
            $endVal
        );

        $metadata = [
            'r2'                   => round($regression['r2'], 3),
            'mae'                  => round($mae, 2),
            'trend_direction'      => $trendDirection,
            'trend_velocity_pct'   => $velocityPct,
            'sample_points'        => $observedCount,
            'data_quality'         => $dataQuality,
            'threshold_limit'      => $thresholdLimit,
            'threshold_alert'      => $thresholdBreached,
            'first_breach_date'    => $firstBreachDate,
            'forecast_start_value' => round($startVal, 2),
            'forecast_end_value'   => round($endVal, 2),
            'recommended_actions'  => $recommendedActions,
        ];

        $summaryForNarrative = [
            'metric_title'            => $title,
            'unit'                    => $unit,
            'observed_days'           => $observedCount,
            'data_quality'            => $dataQuality,
            'historical_latest_value' => $startVal,
            'forecast_end_value'      => $endVal,
            'forecast_end_range'      => [
                'lower' => $predictedSeries[count($predictedSeries) - 1]['lower'] ?? null,
                'upper' => $predictedSeries[count($predictedSeries) - 1]['upper'] ?? null,
            ],
            'trend_direction'         => $trendDirection,
            'trend_velocity_pct'      => $velocityPct,
            'r_squared'               => round($regression['r2'], 3),
            'confidence'              => $confidence,
            'threshold_breached'      => $thresholdBreached,
            'first_breach_date'       => $firstBreachDate,
        ];

        $narrative = $this->gemini->generateText(
            'You are a contract risk & operations analyst assistant. You receive finalized statistics '
                . 'from an ensemble Holt-Linear forecast with 90% confidence intervals. Write ONE concise '
                . 'executive paragraph (2-3 sentences) summarizing the trajectory, confidence band / data quality, '
                . 'and highest-impact preventive action. Never invent numbers absent from the JSON.',
            json_encode($summaryForNarrative)
        );

        if (!$narrative) {
            $narrative = $this->fallbackNarrative($title, $trendDirection, $confidence, $thresholdBreached, $firstBreachDate);
        }

        return PredictiveInsight::updateOrCreate(
            [
                'metric_type'   => $metricType,
                'forecast_date' => $today->toDateString(),
            ],
            [
                'forecast_horizon_days' => 30,
                'historical_series'     => $historical,
                'predicted_series'      => $predictedSeries,
                'confidence'            => $confidence,
                'ai_narrative'          => $narrative,
                'metadata'              => $metadata,
                'generated_at'          => now(),
            ]
        );
    }

    /**
     * Holt's Double Exponential Smoothing (level + linear trend).
     * Weights recent observations more heavily than older points while damping volatility.
     */
    protected function holtLinearSmoothing(array $series, float $alpha = 0.55, float $beta = 0.25): array
    {
        $n = count($series);
        if ($n < 2) {
            return ['level' => (float) ($series[0]['value'] ?? 0.0), 'trend' => 0.0];
        }

        $level = (float) $series[0]['value'];
        $trend = (float) $series[1]['value'] - (float) $series[0]['value'];

        for ($i = 1; $i < $n; $i++) {
            $y = (float) $series[$i]['value'];
            $prevLevel = $level;
            $level = $alpha * $y + (1 - $alpha) * ($level + $trend);
            $trend = $beta * ($level - $prevLevel) + (1 - $beta) * $trend;
        }

        return ['level' => $level, 'trend' => $trend];
    }

    /**
     * Ordinary least-squares linear regression over an evenly-spaced time series.
     */
    protected function linearRegression(array $series): array
    {
        $n = count($series);
        if ($n < 2) {
            $y0 = (float) ($series[0]['value'] ?? 0.0);
            return ['slope' => 0.0, 'intercept' => $y0, 'r2' => 0.0];
        }

        $xs = range(0, $n - 1);
        $ys = array_map(fn ($p) => (float) $p['value'], $series);

        $xMean = array_sum($xs) / $n;
        $yMean = array_sum($ys) / $n;

        $covXY = 0.0;
        $varX = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $covXY += ($xs[$i] - $xMean) * ($ys[$i] - $yMean);
            $varX += ($xs[$i] - $xMean) ** 2;
        }

        $slope = $varX > 0 ? $covXY / $varX : 0.0;
        $intercept = $yMean - $slope * $xMean;

        $ssTot = 0.0;
        $ssRes = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $predicted = $slope * $xs[$i] + $intercept;
            $ssRes += ($ys[$i] - $predicted) ** 2;
            $ssTot += ($ys[$i] - $yMean) ** 2;
        }

        $r2 = $ssTot > 0 ? max(0.0, 1 - ($ssRes / $ssTot)) : 0.0;

        return ['slope' => $slope, 'intercept' => $intercept, 'r2' => $r2];
    }

    protected function clampValue(float $value, float $min, ?float $max): float
    {
        $v = max($min, $value);
        return $max !== null ? min($max, $v) : $v;
    }

    protected function confidenceFromFit(float $r2): string
    {
        if ($r2 >= 0.7) {
            return 'high';
        }
        if ($r2 >= 0.35) {
            return 'medium';
        }
        return 'low';
    }

    protected function buildRecommendedActions(
        string $metricType,
        string $trend,
        bool $breached,
        string $dataQuality,
        float $endVal
    ): array {
        $actions = [];

        if ($metricType === 'risk_score_forecast' && ($breached || $trend === 'increasing')) {
            $actions[] = 'Audit templates against top-cited Playbook Clauses in System Config before new drafts go out.';
            $actions[] = 'Prioritize dual review on high-risk categories showing upward score velocity.';
        } elseif ($metricType === 'approval_time_forecast' && ($breached || $trend === 'increasing')) {
            $actions[] = 'Configure Role Fallbacks or proxy delegations for roles causing approval wait spikes.';
            $actions[] = 'Use Stuck Approvals & Coverage queue to clear pending/on-hold steps over 48h.';
        } elseif ($metricType === 'renewal_workload_forecast' && ($breached || $trend === 'increasing')) {
            $actions[] = sprintf('Schedule renewal outreach early for ~%.0f upcoming expiring contracts.', max(1, $endVal));
        } elseif ($metricType === 'high_risk_volume_forecast' && ($breached || $trend === 'increasing')) {
            $actions[] = 'Cross-reference active contract generator outputs against existing approved contracts.';
        }

        if ($dataQuality === 'sparse_baseline') {
            $actions[] = 'Limited daily history (<3 snapshots); run daily analytics aggregation to tighten prediction bands.';
        }

        return $actions !== [] ? $actions : ['Trajectory stays within normal thresholds; keep routine monitoring active.'];
    }

    protected function fallbackNarrative(
        string $title,
        string $trendDirection,
        string $confidence,
        bool $thresholdBreached,
        ?string $firstBreachDate
    ): string {
        $trendPhrase = match ($trendDirection) {
            'increasing' => 'trending upward',
            'decreasing' => 'trending downward',
            default      => 'holding stable',
        };

        $alertPart = $thresholdBreached && $firstBreachDate
            ? " Alert threshold is projected to be reached around {$firstBreachDate}."
            : ' Projected levels stay within expected thresholds.';

        return "Based on historical ensemble trend analysis, {$title} is {$trendPhrase} over the next 30 days ({$confidence} confidence).{$alertPart}";
    }
}
