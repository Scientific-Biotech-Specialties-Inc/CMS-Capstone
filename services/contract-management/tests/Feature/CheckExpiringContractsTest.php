<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\ContractApprovalStatus;
use App\Models\ContractCategory;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CheckExpiringContractsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse('2026-12-20 09:00:00'));
        DB::table('contract_regions')->insertOrIgnore(['region_name' => 'Luzon']);
        ContractCategory::firstOrCreate(['category_name' => 'Service Agreement'], ['is_active' => true]);
        ContractApprovalStatus::firstOrCreate(['status_name' => 'Approved']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function makeContract(string $code, string $start, string $end): Contract
    {
        return Contract::create([
            'contract_code'      => $code,
            'category_id'        => ContractCategory::first()->category_id,
            'approval_status_id' => ContractApprovalStatus::where('status_name', 'Approved')->first()->approval_status_id,
            'bp_name'            => 'Acme Lab',
            'item_code'          => 'ITM-0001',
            'description'        => 'Test contract',
            'serial_number'      => "SN-{$code}",
            'sbu_number'         => 'SBU-001',
            'region_id'          => DB::table('contract_regions')->first()->region_id,
            'start_date'         => $start,
            'end_date'           => $end,
            'created_by'         => 1,
            'execution_required' => false,
        ]);
    }

    public function test_short_duration_contract_skips_advance_notifications_and_sends_in_app_only_on_expiry_day(): void
    {
        Http::fake(['*' => Http::response(['data' => []], 201)]);

        // 3-day contract expiring tomorrow -> skipped entirely
        $this->makeContract('CTR-SHORT-1', '2026-12-18', '2026-12-21');
        // 3-day contract expiring today -> in-system only (skip_email=true) with contract UID
        $this->makeContract('CTR-SHORT-0', '2026-12-17', '2026-12-20');

        $this->artisan('contracts:check-expiry')->assertExitCode(0);

        Http::assertNotSent(fn ($req) => str_contains($req['message'] ?? '', 'CTR-SHORT-1'));

        Http::assertSent(fn ($req) =>
            ($req['notification_type'] ?? '') === 'expiry_0'
            && ($req['skip_email'] ?? false) === true
            && str_contains($req['message'] ?? '', 'CTR-SHORT-0 is expiring today')
        );
    }

    public function test_standard_contract_sends_email_enabled_expiry_notifications_with_uid(): void
    {
        Http::fake(['*' => Http::response(['data' => []], 201)]);

        // 365-day contract expiring tomorrow -> expiry_1 with skip_email omitted/false
        $this->makeContract('CTR-LONG-1', '2025-12-21', '2026-12-21');
        // 365-day contract expiring today -> expiry_0 with email enabled
        $this->makeContract('CTR-LONG-0', '2025-12-20', '2026-12-20');

        $this->artisan('contracts:check-expiry')->assertExitCode(0);

        Http::assertSent(fn ($req) =>
            ($req['notification_type'] ?? '') === 'expiry_1'
            && empty($req['skip_email'])
            && str_contains($req['message'] ?? '', 'CTR-LONG-1 is expiring tomorrow')
        );

        Http::assertSent(fn ($req) =>
            ($req['notification_type'] ?? '') === 'expiry_0'
            && empty($req['skip_email'])
            && str_contains($req['message'] ?? '', 'CTR-LONG-0 is expiring today')
        );
    }
}
