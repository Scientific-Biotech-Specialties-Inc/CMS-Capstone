<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ContractMarginsTest extends TestCase
{
    public function test_computes_burn_rate_and_true_net_margin_with_serms_data(): void
    {
        Http::fake([
            '*/internal/verify-token*' => Http::response([
                'valid' => true,
                'user' => ['id' => 1, 'role' => 'Admin', 'permissions' => []],
            ], 200),
            '*/internal/contracts/active*' => Http::response([
                'data' => [
                    [
                        'contract_id'    => 10,
                        'contract_code'  => 'CTR-ABC123',
                        'client_name'    => 'Acme Biotech',
                        'category'       => 'Service Agreement',
                        'contract_value' => 100000.00,
                        'start_date'     => '2026-01-01',
                        'end_date'       => '2026-12-31',
                    ],
                ],
            ], 200),
            '*/internal/expenses/by-contract*' => Http::response([
                'data' => [
                    [
                        'contract_id'    => 10,
                        'total_expenses' => 25000.00,
                        'breakdown'      => [
                            'travel'        => 10000.00,
                            'spare_parts'   => 10000.00,
                            'field_service' => 5000.00,
                            'other'         => 0.00,
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->withHeaders(['Authorization' => 'Bearer test-token'])
            ->getJson('/api/analytics/contract-margins');

        $response->assertOk()
            ->assertJsonPath('data.serms_connected', true)
            ->assertJsonPath('data.summary.total_contract_value', 100000)
            ->assertJsonPath('data.summary.total_expenses', 25000)
            ->assertJsonPath('data.summary.total_net_margin', 75000)
            ->assertJsonPath('data.contracts.0.burn_rate_pct', 25)
            ->assertJsonPath('data.contracts.0.true_net_margin', 75000);
    }

    public function test_returns_zeroed_serms_expenses_when_serms_tunnel_returns_530(): void
    {
        Http::fake([
            '*/internal/verify-token*' => Http::response([
                'valid' => true,
                'user' => ['id' => 1, 'role' => 'Admin', 'permissions' => []],
            ], 200),
            '*/internal/contracts/active*' => Http::response([
                'data' => [
                    [
                        'contract_id'    => 10,
                        'contract_code'  => 'CTR-ABC123',
                        'client_name'    => 'Acme Biotech',
                        'category'       => 'Service Agreement',
                        'contract_value' => 100000.00,
                        'start_date'     => '2026-01-01',
                        'end_date'       => '2026-12-31',
                    ],
                ],
            ], 200),
            '*/internal/expenses/by-contract*' => Http::response([], 530),
        ]);

        $response = $this->withHeaders(['Authorization' => 'Bearer test-token'])
            ->getJson('/api/analytics/contract-margins');

        $response->assertOk()
            ->assertJsonPath('data.serms_connected', false)
            ->assertJsonPath('data.summary.total_contract_value', 100000)
            ->assertJsonPath('data.summary.total_expenses', 0)
            ->assertJsonPath('data.summary.total_net_margin', 100000);
    }

    public function test_excludes_pending_contracts_from_kpi_summary_and_clamps_negative_serms_expenses(): void
    {
        Http::fake([
            '*/internal/verify-token*' => Http::response([
                'valid' => true,
                'user' => ['id' => 1, 'role' => 'Admin', 'permissions' => []],
            ], 200),
            '*/internal/contracts/active*' => Http::response([
                'data' => [
                    [
                        'contract_id'     => 10,
                        'contract_code'   => 'CTR-APP-1',
                        'client_name'     => 'Approved Corp',
                        'category'        => 'Service Agreement',
                        'approval_status' => 'Approved',
                        'contract_value'  => 200000.00,
                        'start_date'      => '2026-01-01',
                        'end_date'        => '2026-12-31',
                    ],
                    [
                        'contract_id'     => 11,
                        'contract_code'   => 'CTR-PEN-1',
                        'client_name'     => 'Pending Corp',
                        'category'        => 'Supply Contract',
                        'approval_status' => 'Pending',
                        'contract_value'  => 500000.00,
                        'start_date'      => '2026-01-01',
                        'end_date'        => '2026-12-31',
                    ],
                ],
            ], 200),
            '*/internal/expenses/by-contract*' => Http::response([
                'data' => [
                    [
                        'contract_id'    => 10,
                        'total_expenses' => -15000.00,
                        'breakdown'      => [
                            'travel'        => -5000.00,
                            'spare_parts'   => 0.00,
                            'field_service' => -10000.00,
                            'other'         => 0.00,
                        ],
                    ],
                    [
                        'contract_id'    => 11,
                        'total_expenses' => 80000.00,
                        'breakdown'      => [
                            'travel'        => 80000.00,
                            'spare_parts'   => 0.00,
                            'field_service' => 0.00,
                            'other'         => 0.00,
                        ],
                    ],
                ],
            ], 200),
        ]);

        $response = $this->withHeaders(['Authorization' => 'Bearer test-token'])
            ->getJson('/api/analytics/contract-margins');

        $response->assertOk()
            ->assertJsonCount(2, 'data.contracts')
            ->assertJsonPath('data.summary.contracts_count', 1)
            ->assertJsonPath('data.summary.total_contract_value', 200000)
            ->assertJsonPath('data.summary.total_expenses', 0)
            ->assertJsonPath('data.summary.total_net_margin', 200000)
            ->assertJsonPath('data.contracts.0.actual_expenses', 0)
            ->assertJsonPath('data.contracts.0.expense_breakdown.travel', 0)
            ->assertJsonPath('data.contracts.0.true_net_margin', 200000)
            ->assertJsonPath('data.contracts.1.approval_status', 'Pending')
            ->assertJsonPath('data.contracts.1.actual_expenses', 80000);
    }
}
