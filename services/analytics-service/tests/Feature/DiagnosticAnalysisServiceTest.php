<?php

namespace Tests\Feature;

use App\Models\AggregatedMetric;
use App\Services\DiagnosticAnalysisService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Feature 4: covers that diagnostic insights are computed algorithmically
 * from already-aggregated metrics (no LLM call needed to produce the
 * finding_summary), and that the optional Gemini narrative degrades
 * gracefully (null, not an exception) when the API call fails — never
 * blocking the deterministic diagnostic result.
 */
class DiagnosticAnalysisServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        putenv('GEMINI_API_KEY=test-key');
        $_ENV['GEMINI_API_KEY'] = 'test-key';
    }

    public function test_produces_no_insight_when_no_metrics_exist_yet(): void
    {
        Http::fake();

        $service = app(DiagnosticAnalysisService::class);
        $insights = $service->runAll();

        $this->assertCount(0, $insights);
    }

    public function test_computes_risk_flag_rate_insight_from_aggregated_metrics(): void
    {
        AggregatedMetric::create([
            'metric_type'    => 'avg_risk_score',
            'source_service' => 'ai-service',
            'metric_value'   => 60,
            'metric_date'    => now()->toDateString(),
        ]);

        Http::fake([
            'http://contract-management:8000/api/internal/metrics/contracts/by-segment' => Http::response(['data' => []], 200),
            '*generateContent*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => 'Risk rose slightly this period.']]]]],
            ], 200),
        ]);

        $service = app(DiagnosticAnalysisService::class);
        $insights = $service->runAll();

        $this->assertGreaterThan(0, count($insights));
        $this->assertDatabaseHas('diagnostic_insights', [
            'metric_type' => 'risk_flag_rate',
        ]);

        $insight = collect($insights)->firstWhere('metric_type', 'risk_flag_rate');
        $this->assertNotNull($insight);
        $this->assertEquals(60.0, $insight->finding_summary['current_period_avg']);
        $this->assertSame('Risk rose slightly this period.', $insight->ai_narrative);
    }

    public function test_finding_summary_is_computed_even_if_gemini_narrative_fails(): void
    {
        AggregatedMetric::create([
            'metric_type'    => 'avg_risk_score',
            'source_service' => 'ai-service',
            'metric_value'   => 60,
            'metric_date'    => now()->toDateString(),
        ]);

        Http::fake([
            'http://contract-management:8000/api/internal/metrics/contracts/by-segment' => Http::response(['data' => []], 200),
            '*generateContent*' => Http::response(['error' => 'server error'], 500),
        ]);

        $service = app(DiagnosticAnalysisService::class);
        $insights = $service->runAll();

        $insight = collect($insights)->firstWhere('metric_type', 'risk_flag_rate');
        $this->assertNotNull($insight);
        $this->assertNull($insight->ai_narrative);
        $this->assertEquals(60.0, $insight->finding_summary['current_period_avg']);
    }

    public function test_generates_playbook_deviation_and_bottleneck_root_cause_diagnostics(): void
    {
        AggregatedMetric::create([
            'metric_type'    => 'avg_risk_score',
            'source_service' => 'ai-service',
            'metric_value'   => 6.4,
            'metadata'       => [
                'findings_by_severity'        => ['high' => 4, 'medium' => 3],
                'most_cited_playbook_clauses' => [
                    ['playbook_clause_id' => 1, 'clause_code' => 'LIAB-01', 'title' => 'Liability Cap', 'count' => 4],
                ],
            ],
            'metric_date'    => now()->toDateString(),
        ]);

        AggregatedMetric::create([
            'metric_type'    => 'contracts_avg_approval_hours',
            'source_service' => 'contract-management',
            'metric_value'   => 52.0,
            'metric_date'    => now()->toDateString(),
        ]);

        AggregatedMetric::create([
            'metric_type'    => 'high_risk_approvals_escalated',
            'source_service' => 'contract-management',
            'metric_value'   => 2,
            'metadata'       => [
                'rejection_rate_pct'  => 22.5,
                'stuck_tasks_by_role' => [
                    ['role_name' => 'Finance Manager', 'total_stuck' => 3, 'on_hold_count' => 2, 'escalated_count' => 1, 'avg_wait_hours' => 64.0],
                ],
            ],
            'metric_date'    => now()->toDateString(),
        ]);

        Http::fake([
            'http://contract-management:8000/api/internal/metrics/contracts/by-segment' => Http::response(['data' => []], 200),
            '*generateContent*' => Http::response(['error' => 'offline'], 500),
        ]);

        $insights = app(DiagnosticAnalysisService::class)->runAll();

        $playbook = collect($insights)->firstWhere('metric_type', 'playbook_deviation_drivers');
        $this->assertNotNull($playbook);
        $this->assertStringContainsString('LIAB-01', $playbook->finding_summary['root_causes'][0] ?? '');

        $sla = collect($insights)->firstWhere('metric_type', 'approval_sla_bottleneck');
        $this->assertNotNull($sla);
        $this->assertSame('high', $sla->finding_summary['severity'] ?? null);
        $this->assertStringContainsString('Finance Manager', $sla->finding_summary['root_causes'][0] ?? '');
    }
}
