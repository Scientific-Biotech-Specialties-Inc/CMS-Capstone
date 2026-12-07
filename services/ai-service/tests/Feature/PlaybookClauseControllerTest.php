<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\AuditLog;
use Illuminate\Database\Schema\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Fluent;
use Mockery;
use Tests\TestCase;

final class PlaybookClauseControllerTest extends TestCase
{
    private array $authUser = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite.database' => ':memory:',
            'app.internal_service_secret' => 'ai-internal-secret',
        ]);
        putenv('INTERNAL_SERVICE_SECRET=ai-internal-secret');
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        $connection = DB::connection('sqlite');
        $connection->setSchemaGrammar(new class($connection) extends SQLiteGrammar {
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

        $this->authUser = [
            'id' => 1,
            'email' => 'admin@sbsi.com',
            'first_name' => 'Admin',
            'last_name' => 'User',
            'role' => 'Admin',
            'department' => 'IT',
            'permissions' => ['cms.contracts.view'],
        ];

        Http::fake(function (\Illuminate\Http\Client\Request $request) {
            $url = $request->url();
            if (str_contains($url, '/internal/verify-token')) {
                return Http::response(['valid' => true, 'user' => $this->authUser], 200);
            }
            if (str_contains($url, '/verify-password')) {
                return ($request['password'] ?? '') === 'ValidPass123!'
                    ? Http::response(['valid' => true, 'message' => 'Password verified.'], 200)
                    : Http::response(['valid' => false, 'message' => 'Invalid password.'], 400);
            }
            if (str_contains($url, '/internal/audit-event')) {
                return Http::response(['ok' => true], 200);
            }
            return Http::response([], 404);
        });
    }

    public function test_non_admin_cannot_view_or_edit_playbook_clauses(): void
    {
        $this->authUser['role'] = 'Sales';

        $this->withToken('tok')->getJson('/api/playbook-clauses')->assertStatus(403);
        $this->withToken('tok')->postJson('/api/playbook-clauses', [
            'clause_code' => 'NEW-01',
            'title' => 'New Rule',
            'category' => 'General',
            'standard_text' => 'Must include clear SLA terms.',
            'remark' => 'Adding SLA rule',
            'password' => 'ValidPass123!',
        ])->assertStatus(403);
    }

    public function test_admin_can_update_clause_with_remark_and_password_records_audit_and_clears_embedding(): void
    {
        $clauseId = DB::table('playbook_clauses')->insertGetId([
            'clause_code' => 'PAY-01',
            'title' => 'Standard Payment Terms',
            'standard_text' => 'Payment due within 30 days of invoice.',
            'category' => 'Payment Terms',
            'is_active' => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('embeddings')->insert([
            'entity_type' => 'playbook_clause',
            'entity_id' => $clauseId,
            'embedding' => '[0.1,0.2]',
            'model_name' => 'gemini-embedding-001',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Missing remark -> 422
        $this->withToken('tok')->putJson("/api/playbook-clauses/{$clauseId}", [
            'title' => 'Standard Payment Terms',
            'category' => 'Payment Terms',
            'standard_text' => 'Payment due within 45 days of invoice.',
            'is_active' => true,
            'password' => 'ValidPass123!',
        ])->assertStatus(422)->assertJsonValidationErrors(['remark']);

        // Wrong password -> 422
        $this->withToken('tok')->putJson("/api/playbook-clauses/{$clauseId}", [
            'title' => 'Standard Payment Terms',
            'category' => 'Payment Terms',
            'standard_text' => 'Payment due within 45 days of invoice.',
            'is_active' => true,
            'remark' => 'Extended standard payment window to 45 days',
            'password' => 'WrongPass!',
        ])->assertStatus(422);

        // Valid remark + password -> 200, embedding cleared, audit written + forwarded
        $this->withToken('tok')->putJson("/api/playbook-clauses/{$clauseId}", [
            'title' => 'Standard Payment Terms',
            'category' => 'Payment Terms',
            'standard_text' => 'Payment due within 45 days of invoice.',
            'is_active' => true,
            'remark' => 'Extended standard payment window to 45 days',
            'password' => 'ValidPass123!',
        ])->assertOk()
            ->assertJsonPath('data.last_edit_remark', 'Extended standard payment window to 45 days')
            ->assertJsonPath('data.updated_by_name', 'Admin User');

        $this->assertDatabaseMissing('embeddings', [
            'entity_type' => 'playbook_clause',
            'entity_id' => $clauseId,
        ]);

        $audit = AuditLog::where('entity_type', 'PlaybookClause')->where('entity_id', $clauseId)->first();
        $this->assertNotNull($audit);
        $this->assertSame('playbook_clause_updated', $audit->action);
        $this->assertSame('Admin', $audit->user_role);
        $this->assertSame('Extended standard payment window to 45 days', $audit->new_data['remark'] ?? null);
        $this->assertSame('Payment due within 30 days of invoice.', $audit->old_data['standard_text'] ?? null);

        $this->withToken('tok')->getJson("/api/playbook-clauses/{$clauseId}/history")
            ->assertOk()
            ->assertJsonCount(1, 'data');

        Http::assertSent(fn ($req) =>
            str_contains($req->url(), '/internal/audit-event')
            && $req['entity_type'] === 'PlaybookClause'
            && $req['user_name'] === 'Admin User'
            && ($req['new_data']['remark'] ?? null) === 'Extended standard payment window to 45 days'
        );
    }
}
