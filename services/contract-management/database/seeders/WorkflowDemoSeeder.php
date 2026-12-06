<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\ApprovalInstance;
use App\Models\ApprovalTask;
use App\Models\Contract;
use App\Models\ContractApprovalStatus;
use App\Models\ContractStatus;
use App\Models\Workflow;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Non-destructive demo seeder for workflow-tracked contracts.
 *
 * Run explicitly AFTER ContractLookupSeeder and WorkflowTestSeeder:
 *   php artisan db:seed --class="Database\Seeders\WorkflowDemoSeeder" --force
 *
 * Never truncates tables and skips any DEMO-WF-* item_code that already exists.
 * End dates are 2-3 years in the future so Brevo expiry alerts are not triggered.
 */
class WorkflowDemoSeeder extends Seeder
{
    public function run(): void
    {
        $workflows = Workflow::with(['steps.workflowStepRoles'])
            ->where('status', 'active')
            ->whereNull('superseded_at')
            ->orderBy('id')
            ->get();

        if ($workflows->isEmpty()) {
            $this->command?->warn('No active workflows found. Run ContractLookupSeeder and WorkflowTestSeeder first.');
            return;
        }

        $approvalStatuses = ContractApprovalStatus::pluck('approval_status_id', 'status_name');
        $workflowStatuses = ContractStatus::pluck('status_id', 'status_name');
        $regionId = DB::table('contract_regions')->value('region_id');
        $actorUserId = (int) env('SEED_DEMO_USER_ID', 1);

        $cases = [
            [
                'item_code'        => 'DEMO-WF-001',
                'bp_name'          => "St. Luke's Medical Center",
                'description'      => 'Annual hematology analyzer reagent supply and preventive maintenance.',
                'approval_status'  => 'Pending',
                'workflow_status'  => null,
                'instance_status'  => 'in_progress',
                'task_status'      => 'pending',
                'comment'          => null,
                'rejection_reason' => null,
            ],
            [
                'item_code'        => 'DEMO-WF-002',
                'bp_name'          => 'Makati Medical Center',
                'description'      => 'Automated immunoassay platform lease and calibration agreement.',
                'approval_status'  => 'Pending',
                'workflow_status'  => null,
                'instance_status'  => 'in_progress',
                'task_status'      => 'pending',
                'comment'          => null,
                'rejection_reason' => null,
            ],
            [
                'item_code'        => 'DEMO-WF-003',
                'bp_name'          => 'The Medical City',
                'description'      => 'Clinical chemistry diagnostics service level agreement.',
                'approval_status'  => 'Approved',
                'workflow_status'  => 'SBSI Review',
                'instance_status'  => 'approved',
                'task_status'      => 'approved',
                'comment'          => 'Pricing and SLA terms verified.',
                'rejection_reason' => null,
            ],
            [
                'item_code'        => 'DEMO-WF-004',
                'bp_name'          => 'Asian Hospital and Medical Center',
                'description'      => 'LIS interface middleware deployment and annual support.',
                'approval_status'  => 'Approved',
                'workflow_status'  => 'Client Review',
                'instance_status'  => 'approved',
                'task_status'      => 'approved',
                'comment'          => 'Approved for partner legal review.',
                'rejection_reason' => null,
            ],
            [
                'item_code'        => 'DEMO-WF-005',
                'bp_name'          => 'Philippine General Hospital',
                'description'      => 'Blood bank screening equipment maintenance contract.',
                'approval_status'  => 'Approved',
                'workflow_status'  => 'Signed',
                'instance_status'  => 'approved',
                'task_status'      => 'approved',
                'comment'          => 'All commercial terms approved.',
                'rejection_reason' => null,
            ],
            [
                'item_code'        => 'DEMO-WF-006',
                'bp_name'          => 'Chong Hua Hospital',
                'description'      => 'Point-of-care blood gas analyzer placement proposal.',
                'approval_status'  => 'Rejected',
                'workflow_status'  => null,
                'instance_status'  => 'revisions_required',
                'task_status'      => 'rejected',
                'comment'          => 'Please attach updated reagent volume commitment.',
                'rejection_reason' => 'Please attach updated reagent volume commitment.',
            ],
        ];

        $created = 0;
        $skipped = 0;

        foreach ($cases as $index => $case) {
            if (Contract::where('item_code', $case['item_code'])->exists()) {
                $skipped++;
                continue;
            }

            $workflow = $workflows[$index % $workflows->count()];
            $step = $workflow->steps->sortBy('order_index')->first();
            $stepRole = $step?->workflowStepRoles->first();

            if (!$step || !$stepRole) {
                $skipped++;
                continue;
            }

            $approvalStatusId = $approvalStatuses[$case['approval_status']] ?? null;
            $workflowStatusId = $case['workflow_status'] !== null
                ? ($workflowStatuses[$case['workflow_status']] ?? null)
                : null;

            DB::transaction(function () use (
                $case,
                $index,
                $workflow,
                $step,
                $stepRole,
                $approvalStatusId,
                $workflowStatusId,
                $regionId,
                $actorUserId
            ): void {
                $isApproved = $case['approval_status'] === 'Approved';

                $contract = Contract::create([
                    'category_id'          => $workflow->contract_type_id,
                    'approval_status_id'   => $approvalStatusId,
                    'workflow_status_id'   => $workflowStatusId,
                    'region_id'            => $regionId,
                    'bp_name'              => $case['bp_name'],
                    'item_code'            => $case['item_code'],
                    'description'          => $case['description'],
                    'serial_number'        => sprintf('SN-DEMO-%03d', $index + 1),
                    'sbsi_branch'          => 'Main Office',
                    'sbu_number'           => 'SBU-001',
                    'contract_value'       => 250000 + ($index * 75000),
                    'start_date'           => now()->subDays(14)->toDateString(),
                    'end_date'             => now()->addYears(2 + ($index % 2))->toDateString(),
                    'created_by'           => $actorUserId,
                    'execution_required'   => $isApproved,
                    'internal_approved_at' => $isApproved ? now()->subDays(3) : null,
                    'rejection_reason'     => $case['rejection_reason'],
                ]);

                $instance = ApprovalInstance::create([
                    'contract_id'     => $contract->contract_id,
                    'workflow_id'     => $workflow->id,
                    'run_number'      => 1,
                    'current_step_id' => $case['instance_status'] === 'approved' ? null : $step->id,
                    'status'          => $case['instance_status'],
                ]);

                $acted = $case['task_status'] !== 'pending';

                ApprovalTask::create([
                    'instance_id'      => $instance->id,
                    'step_id'          => $step->id,
                    'auth_role_id'     => $stepRole->auth_role_id,
                    'status'           => $case['task_status'],
                    'acted_by_user_id' => $acted ? $actorUserId : null,
                    'acted_at'         => $acted ? now()->subDays(2) : null,
                    'comment'          => $case['comment'],
                ]);
            });

            $created++;
        }

        $this->command?->info("WorkflowDemoSeeder: created {$created} demo workflow contract(s), skipped {$skipped}.");
    }
}
