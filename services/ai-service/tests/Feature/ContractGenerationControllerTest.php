<?php

namespace Tests\Feature;

use App\Services\Gemini\GeminiClient;
use Illuminate\Database\Schema\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Fluent;
use Mockery;
use Tests\TestCase;

final class ContractGenerationControllerTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
        ]);
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        $connection = DB::connection('sqlite');
        $connection->setSchemaGrammar(new class($connection) extends SQLiteGrammar
        {
            protected function typeVector(Fluent $column): string
            {
                return isset($column->dimensions) && $column->dimensions !== ''
                    ? "vector({$column->dimensions})"
                    : 'vector';
            }
        });

        $database = Mockery::mock(DB::getFacadeRoot())->makePartial();
        $database->shouldReceive('statement')
            ->once()
            ->with('CREATE EXTENSION IF NOT EXISTS vector')
            ->andReturnTrue();
        DB::swap($database);

        $this->artisan('migrate:fresh', ['--database' => 'sqlite', '--force' => true])
            ->assertExitCode(0);
    }

    private function fakeAuth(string $role = 'Sales', int $id = 1): void
    {
        Http::fake([
            'http://auth-service:8000/api/internal/verify-token' => Http::response([
                'valid' => true,
                'user'  => ['id' => $id, 'role' => $role, 'permissions' => []],
            ], 200),
        ]);
    }

    public function test_rejects_unauthenticated_request(): void
    {
        $response = $this->postJson('/api/contracts/generate', []);
        $response->assertStatus(401);
    }

    public function test_validates_required_fields(): void
    {
        $this->fakeAuth();

        $response = $this->withHeader('Authorization', 'Bearer valid-token')
            ->postJson('/api/contracts/generate', []);

        $response->assertStatus(422)
            ->assertJsonValidationErrors([
                'business_partner',
                'category',
                'item_code',
                'description',
                'serial_number',
                'sbu_number',
                'region',
                'start_date',
                'end_date',
                'contract_value',
            ]);
    }

    public function test_rejects_non_positive_contract_value(): void
    {
        $this->fakeAuth();

        foreach ([0, -100] as $invalidValue) {
            $response = $this->withHeader('Authorization', 'Bearer valid-token')
                ->postJson('/api/contracts/generate', [
                    'business_partner' => 'Acme Technologies',
                    'category'         => 'Service Agreement',
                    'item_code'        => 'ITM-0041',
                    'description'      => 'Core Network Maintenance',
                    'serial_number'    => 'SN-2026-0041',
                    'sbu_number'       => 'SBU-001',
                    'region'           => 'Luzon',
                    'start_date'       => '2026-01-01',
                    'end_date'         => '2026-12-31',
                    'contract_value'   => $invalidValue,
                ]);

            $response->assertStatus(422)
                ->assertJsonValidationErrors(['contract_value']);
        }
    }

    public function test_generates_non_monetary_mou_contract_when_no_monetary_value_is_true(): void
    {
        $this->fakeAuth();

        $geminiMock = Mockery::mock(GeminiClient::class);
        $geminiMock->shouldReceive('generateJson')->once()->andReturn(null);
        $this->app->instance(GeminiClient::class, $geminiMock);

        $response = $this->withHeader('Authorization', 'Bearer valid-token')
            ->postJson('/api/contracts/generate', [
                'business_partner'  => 'Partner Hospital',
                'category'          => 'Partnership Agreement',
                'item_code'         => 'MOU-001',
                'description'       => 'Memorandum of Understanding for joint diagnostics pilot',
                'serial_number'     => 'MOU-2026-001',
                'sbu_number'        => 'SBU-001',
                'region'            => 'Luzon',
                'start_date'        => '2026-01-01',
                'end_date'          => '2026-12-31',
                'no_monetary_value' => true,
            ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.metadata.no_monetary_value', true)
            ->assertJsonPath('data.metadata.contract_value', null);

        $html = $response->json('data.html_content');
        $this->assertStringContainsString('No fixed monetary value (MOU / Rate Card basis', $html);
        $this->assertStringNotContainsString('PHP 0.00', $html);
    }

    public function test_generates_contract_using_fallback_when_gemini_returns_null(): void
    {
        $this->fakeAuth();

        $geminiMock = Mockery::mock(GeminiClient::class);
        $geminiMock->shouldReceive('generateJson')
            ->once()
            ->andReturn(null);

        $this->app->instance(GeminiClient::class, $geminiMock);

        $payload = [
            'business_partner' => 'Acme Technologies',
            'category'         => 'Service Agreement',
            'item_code'        => 'ITM-0041',
            'description'      => 'Core Network Maintenance',
            'serial_number'    => 'SN-2026-0041',
            'sbu_number'       => 'SBU-001',
            'region'           => 'Luzon',
            'start_date'       => '2026-01-01',
            'end_date'         => '2026-12-31',
            'contract_value'   => 250000,
        ];

        $response = $this->withHeader('Authorization', 'Bearer valid-token')
            ->postJson('/api/contracts/generate', $payload);

        $response->assertStatus(200)
            ->assertJson([
                'status' => 'success',
                'source' => 'template_engine',
            ])
            ->assertJsonPath('data.title', 'COMMERCIAL SERVICES AGREEMENT - Acme Technologies');

        $content = $response->json('data.html_content');
        $this->assertStringContainsString('Acme Technologies', $content);
        $this->assertStringContainsString('ITM-0041', $content);
        $this->assertStringContainsString('SN-2026-0041', $content);
        $this->assertStringContainsString('SERVICE LEVEL AGREEMENT (SLA)', $content);
    }

    public function test_generates_category_specific_contracts_with_tailored_blueprints(): void
    {
        $this->fakeAuth();

        $categories = [
            'Supply Contract'       => ['COMMERCIAL SUPPLY CONTRACT', 'PURCHASER', 'INSPECTION, ACCEPTANCE'],
            'Equipment Lease'       => ['EQUIPMENT LEASE AGREEMENT', 'LESSEE', 'RENTAL CHARGES, SECURITY DEPOSIT'],
            'Equipment Maintenance' => ['EQUIPMENT MAINTENANCE & SERVICING AGREEMENT', 'MAINTENANCE PROVIDER', 'PREVENTIVE MAINTENANCE SCHEDULE'],
            'Partnership Agreement' => ['STRATEGIC PARTNERSHIP & COLLABORATION AGREEMENT', 'FIRST PARTNER', 'JOINT GOVERNANCE'],
        ];

        $geminiMock = Mockery::mock(GeminiClient::class);
        $geminiMock->shouldReceive('generateJson')->andReturn(null);
        $this->app->instance(GeminiClient::class, $geminiMock);

        foreach ($categories as $category => [$expectedTitlePrefix, $expectedRole, $expectedClause]) {

            $payload = [
                'business_partner' => 'Partner Corp',
                'category'         => $category,
                'item_code'        => 'CODE-100',
                'description'      => 'Industrial Machinery Item',
                'serial_number'    => 'SER-999',
                'sbu_number'       => 'SBU-002',
                'region'           => 'Visayas',
                'start_date'       => '2026-02-01',
                'end_date'         => '2027-02-01',
                'contract_value'   => 500000,
            ];

            $response = $this->withHeader('Authorization', 'Bearer valid-token')
                ->postJson('/api/contracts/generate', $payload);

            $response->assertStatus(200);
            $this->assertStringStartsWith($expectedTitlePrefix, $response->json('data.title'));

            $html = $response->json('data.html_content');
            $this->assertStringContainsString($expectedRole, $html);
            $this->assertStringContainsString($expectedClause, $html);
            $this->assertStringContainsString('crms-page-break', $html);
            $this->assertStringContainsString('crms-quill-table', $html);
            $this->assertStringContainsString('data-signature-block="true"', $html);
        }
    }

    public function test_injects_active_playbook_clauses_cross_references_exemplars_and_signature_names(): void
    {
        $this->fakeAuth();

        DB::table('playbook_clauses')->insert([
            'clause_code'   => 'CUSTOM-99',
            'title'         => 'Cold-Chain Calibration Protocol',
            'category'      => 'Regulatory Compliance',
            'standard_text' => 'All temperature-sensitive reagents must ship with calibrated data loggers.',
            'is_active'     => true,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        $docClientMock = Mockery::mock(\App\Services\ContractDocumentClient::class);
        $docClientMock->shouldReceive('fetchCategoryExemplars')
            ->once()
            ->with('Supply Contract')
            ->andReturn([
                'count'                 => 3,
                'typical_duration_days' => 365,
                'common_regions'        => ['Luzon'],
                'exemplars'             => [[
                    'contract_code' => 'CNT-2026-001',
                    'region'        => 'Luzon',
                    'sbu_number'    => 'SBU-01',
                    'description'   => 'Hospital Diagnostic Reagents',
                ]],
            ]);
        $this->app->instance(\App\Services\ContractDocumentClient::class, $docClientMock);

        $geminiMock = Mockery::mock(GeminiClient::class);
        $geminiMock->shouldReceive('generateJson')->once()->andReturn(null);
        $this->app->instance(GeminiClient::class, $geminiMock);

        $response = $this->withHeader('Authorization', 'Bearer valid-token')
            ->postJson('/api/contracts/generate', [
                'business_partner'             => 'Mindanao Hospital Center',
                'category'                     => 'Supply Contract',
                'item_code'                    => 'RG-200',
                'description'                  => 'Automated Hematology Reagents',
                'serial_number'                => 'SN-REG-99',
                'sbu_number'                   => 'SBU-02',
                'region'                       => 'Mindanao',
                'start_date'                   => '2026-03-01',
                'end_date'                     => '2027-03-01',
                'contract_value'               => 1250000,
                'contract_amount'              => 'PHP 1,250,000.00',
                'payment_terms'                => 'Net 30 days via check',
                'first_party_signatory_name'   => 'Dr. Elena Santos',
                'first_party_signatory_title'  => 'President & CEO',
                'second_party_signatory_name'  => 'Atty. Marco Reyes',
                'second_party_signatory_title' => 'Medical Director',
            ])
            ->assertOk()
            ->assertJsonPath('data.context_used.playbook_clauses_count', 1)
            ->assertJsonPath('data.context_used.exemplars_referenced', 3);

        $html = $response->json('data.html_content');
        $this->assertStringContainsString('SCIENTIFIC BIOTECH SPECIALTIES, INC. (SBSI)', $html);
        $this->assertStringContainsString('PHP 1,250,000.00', $html);
        $this->assertStringContainsString('Cold-Chain Calibration Protocol', $html);
        $this->assertStringContainsString('3 approved Supply Contract precedent(s)', $html);
        $this->assertStringContainsString('crms-signature-space', $html);
        $this->assertStringContainsString('Dr. Elena Santos', $html);
        $this->assertStringContainsString('Atty. Marco Reyes', $html);
    }
}
