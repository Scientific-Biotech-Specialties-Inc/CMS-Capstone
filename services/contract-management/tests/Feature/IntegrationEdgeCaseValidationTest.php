<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\NotifyTsOfContractUpdateJob;
use App\Models\Contract;
use App\Models\ContractApprovalStatus;
use App\Models\ContractCategory;
use App\Models\Product;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class IntegrationEdgeCaseValidationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        DB::table('contract_regions')->insertOrIgnore(['region_name' => 'Luzon']);
        ContractApprovalStatus::firstOrCreate(['status_name' => 'Draft']);
        ContractApprovalStatus::firstOrCreate(['status_name' => 'Approved']);
        ContractCategory::firstOrCreate(['category_name' => 'Service Agreement'], ['is_active' => true]);
    }

    public function test_serms_recurring_expense_validates_bounds_and_is_idempotent_by_source_reference_id(): void
    {
        config(['services.internal.secret' => 'test-secret']);
        $headers = ['X-Internal-Secret' => 'test-secret'];

        // Reversed period dates + overflow spend + negative forwarded_by
        $this->withHeaders($headers)->postJson('/api/internal/contract-requests/from-serms', [
            'vendor_name'         => 'Bad Vendor',
            'service_description' => 'Bad Dates',
            'occurrence_count'    => 2,
            'total_spend'         => 9999999999999.99,
            'period_start'        => '2026-12-31',
            'period_end'          => '2026-01-01',
            'forwarded_by'        => -1,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['total_spend', 'period_end', 'forwarded_by']);

        $validPayload = [
            'vendor_name'         => 'Good Vendor',
            'service_description' => 'Preventive Maintenance',
            'category'            => 'Arbitrary Unlisted Category',
            'occurrence_count'    => 3,
            'total_spend'         => 75000,
            'period_start'        => '2026-01-01',
            'period_end'          => '2026-06-30',
            'source_reference_id' => 'SERMS-REC-123',
            'forwarded_by'        => 5,
        ];

        $first = $this->withHeaders($headers)
            ->postJson('/api/internal/contract-requests/from-serms', $validPayload)
            ->assertCreated();

        // Arbitrary category string must not create a new category row.
        $this->assertDatabaseMissing('contract_categories', ['category_name' => 'Arbitrary Unlisted Category']);

        $second = $this->withHeaders($headers)
            ->postJson('/api/internal/contract-requests/from-serms', $validPayload)
            ->assertOk()
            ->assertJsonPath('data.duplicate', true);

        $this->assertSame($first->json('data.contract_id'), $second->json('data.contract_id'));
    }

    public function test_prs_closing_outcome_rejects_reversed_dates_and_negative_sbu(): void
    {
        config(['services.prs.inbound_key' => 'test-prs-key']);

        $this->withToken('test-prs-key')
            ->postJson('/api/integrations/v1/prs/closing-outcomes', [
                'prs_activity_id' => 99,
                'outcome'         => 'Won',
                'start_date'      => '2027-01-01',
                'end_date'        => '2026-01-01',
                'product'         => ['product_name' => 'Analyzer', 'sbu' => -3],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['end_date', 'product.sbu']);

        $this->assertNull(Product::parseSbuInt('-5'));
    }

    public function test_prs_products_sync_rejects_batch_over_100(): void
    {
        config(['services.prs.inbound_key' => 'test-prs-key']);
        $products = array_fill(0, 101, ['product_name' => 'Batch Item']);

        $this->withToken('test-prs-key')
            ->postJson('/api/integrations/v1/prs/products/sync', ['products' => $products])
            ->assertStatus(422);
    }

    public function test_ts_webhook_deduplicates_event_id_and_notify_job_fails_closed_without_key(): void
    {
        config([
            'services.ts.inbound_key'  => 'test-ts-key',
            'services.ts.outbound_key' => '',
            'services.ts.webhook_url'  => 'https://ts.example/webhook',
        ]);

        $this->withHeaders(['X-Internal-Secret' => 'test-ts-key'])
            ->postJson('/api/integrations/v1/ts/webhook', [
                'event_id' => 'evt-unique-001',
                'event'    => 'service.completed',
            ])
            ->assertStatus(202);

        $this->withHeaders(['X-Internal-Secret' => 'test-ts-key'])
            ->postJson('/api/integrations/v1/ts/webhook', [
                'event_id' => 'evt-unique-001',
                'event'    => 'service.completed',
            ])
            ->assertOk()
            ->assertJsonPath('duplicate', true);

        Http::fake();
        config(['services.ts.inbound_key' => '', 'services.ts.outbound_key' => '']);
        $approvedId = ContractApprovalStatus::where('status_name', 'Approved')->value('approval_status_id');
        $catId = ContractCategory::first()->category_id;
        $regionId = DB::table('contract_regions')->first()->region_id;
        $contract = Contract::create([
            'category_id'        => $catId,
            'approval_status_id' => $approvedId,
            'bp_name'            => 'TS Test Corp',
            'item_code'          => 'ITM-TS-1',
            'description'        => 'TS Equipment',
            'serial_number'      => 'SN-TS-1',
            'sbu_number'         => 'SBU-001',
            'region_id'          => $regionId,
            'start_date'         => '2026-01-01',
            'end_date'           => '2027-01-01',
        ]);

        (new NotifyTsOfContractUpdateJob((int) $contract->contract_id))->handle();
        Http::assertNothingSent();
    }
}
