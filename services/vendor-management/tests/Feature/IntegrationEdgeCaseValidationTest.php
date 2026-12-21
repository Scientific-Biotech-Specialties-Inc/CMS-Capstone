<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Supplier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class IntegrationEdgeCaseValidationTest extends TestCase
{
    use RefreshDatabase;

    public function test_serms_reimbursement_webhook_rejects_negative_amount_and_bad_date_and_caps_batch(): void
    {
        config(['services.internal.secret' => 'test-secret']);
        $headers = ['X-Internal-Secret' => 'test-secret'];

        $this->withHeaders($headers)
            ->postJson('/api/internal/reimbursements/webhook', [
                'reimbursements' => [
                    [
                        'reimbursement_id' => 1,
                        'amount'           => -250,
                        'created_at'       => 'not-a-date',
                    ],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['items.0.amount', 'items.0.created_at']);

        $tooMany = array_map(
            static fn (int $i): array => ['reimbursement_id' => $i, 'amount' => 10],
            range(1, 201)
        );
        $this->withHeaders($headers)
            ->postJson('/api/internal/reimbursements/webhook', ['reimbursements' => $tooMany])
            ->assertStatus(422);
    }

    public function test_vendor_suggest_dedupes_source_receipt_id_and_rejects_negative_submitted_by(): void
    {
        config(['services.internal.secret' => 'test-secret']);
        $headers = ['X-Internal-Secret' => 'test-secret'];

        $this->withHeaders($headers)
            ->postJson('/api/internal/vendors/suggest', [
                'vendor_name'  => 'New Merchant',
                'submitted_by' => -5,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['submitted_by']);

        $first = $this->withHeaders($headers)
            ->postJson('/api/internal/vendors/suggest', [
                'vendor_name'       => 'New Merchant',
                'source_receipt_id' => 'RCPT-900',
                'submitted_by'      => 1,
            ])
            ->assertCreated();

        $second = $this->withHeaders($headers)
            ->postJson('/api/internal/vendors/suggest', [
                'vendor_name'       => 'New Merchant',
                'source_receipt_id' => 'RCPT-900',
                'submitted_by'      => 1,
            ])
            ->assertOk();

        $this->assertSame($first->json('data.id'), $second->json('data.id'));
    }

    public function test_prs_institutions_sync_rejects_batch_over_100(): void
    {
        config(['services.prs.inbound_key' => 'test-prs-key']);
        $items = array_fill(0, 101, [
            'institution_name' => 'Hospital',
            'address'          => 'Manila',
            'class_tier'       => 'Class A',
        ]);

        $this->withToken('test-prs-key')
            ->postJson('/api/integrations/v1/prs/institutions/sync', ['institutions' => $items])
            ->assertStatus(422);
    }
}
