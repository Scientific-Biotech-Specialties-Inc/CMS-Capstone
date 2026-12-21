<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\ApprovalInstance;
use App\Models\ApprovalTask;
use App\Models\Contract;
use Database\Seeders\ContractLookupSeeder;
use Database\Seeders\WorkflowDemoSeeder;
use Database\Seeders\WorkflowTestSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class WorkflowDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_demo_workflow_contracts_idempotently(): void
    {
        $this->seed(ContractLookupSeeder::class);
        $this->seed(WorkflowTestSeeder::class);

        $this->seed(WorkflowDemoSeeder::class);
        $this->seed(WorkflowDemoSeeder::class);

        $this->assertSame(6, Contract::where('item_code', 'like', 'DEMO-WF-%')->count());
        $this->assertSame(6, ApprovalInstance::count());
        $this->assertSame(6, ApprovalTask::count());

        $this->assertSame(2, ApprovalInstance::where('status', 'in_progress')->count());
        $this->assertSame(3, ApprovalInstance::where('status', 'approved')->count());
        $this->assertSame(1, ApprovalInstance::where('status', 'revisions_required')->count());

        $this->assertSame(2, ApprovalTask::where('status', 'pending')->count());
        $this->assertSame(3, ApprovalTask::where('status', 'approved')->count());
        $this->assertSame(1, ApprovalTask::where('status', 'rejected')->count());
    }
}
