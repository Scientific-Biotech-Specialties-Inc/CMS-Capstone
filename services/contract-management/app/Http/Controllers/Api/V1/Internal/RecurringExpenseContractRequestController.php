<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Internal;

use App\Http\Controllers\Controller;
use App\Jobs\SyncContractToMeilisearch;
use App\Models\Contract;
use App\Models\ContractApprovalStatus;
use App\Models\ContractCategory;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Throwable;

/**
 * SERMS Integration (1.3): Converts a recurring-expense purchase history
 * summary forwarded by SERMS Accounting into an editable CMS Draft contract.
 */
final class RecurringExpenseContractRequestController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'vendor_name'         => 'required|string|max:255',
            'tin_number'          => 'nullable|string|max:100',
            'service_description' => 'required|string|max:2000',
            'category'            => 'nullable|string|max:255',
            'region'              => 'nullable|string|max:100',
            'occurrence_count'    => 'required|integer|min:1',
            'total_spend'         => 'required|numeric|min:0|max:999999999999.99',
            'period_start'        => 'required|date',
            'period_end'          => 'required|date|after_or_equal:period_start',
            'source_reference_id' => 'nullable|string|max:100',
            'forwarded_by'        => 'nullable|integer|min:1',
            'forwarded_by_name'   => 'nullable|string|max:255',
            'expense_items'       => 'nullable|array',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $data = $validator->validated();

        if (!empty($data['source_reference_id'])) {
            $existing = Contract::with('approvalStatus')
                ->where('source_system', 'SERMS')
                ->where('source_reference_id', $data['source_reference_id'])
                ->first();

            if ($existing) {
                return response()->json([
                    'data' => [
                        'contract_id'                => $existing->contract_id,
                        'contract_code'              => $existing->contract_code,
                        'client_name'                => $existing->bp_name,
                        'contract_value'             => $existing->contract_value !== null ? (float) $existing->contract_value : null,
                        'source_system'              => $existing->source_system,
                        'source_reference_id'        => $existing->source_reference_id,
                        'supporting_expense_summary' => $existing->supporting_expense_summary,
                        'approval_status'            => $existing->approvalStatus?->status_name ?? 'Draft',
                        'workflow_status'            => null,
                        'duplicate'                  => true,
                    ],
                ], 200);
            }
        }

        $requestedCategory = trim((string) ($data['category'] ?? ''));
        $category = ($requestedCategory !== ''
            ? ContractCategory::query()
                ->where('is_active', true)
                ->whereRaw('LOWER(category_name) = ?', [mb_strtolower($requestedCategory)])
                ->first()
            : null)
            ?? ContractCategory::query()->where('category_name', 'Service Agreement')->first()
            ?? ContractCategory::query()->where('is_active', true)->orderBy('category_id')->first()
            ?? ContractCategory::firstOrCreate(['category_name' => 'Service Agreement']);

        $draftApproval = ContractApprovalStatus::firstOrCreate(['status_name' => 'Draft']);

        $regionName = $data['region'] ?? 'Luzon';
        $regionId = DB::table('contract_regions')->where('region_name', $regionName)->value('region_id')
            ?? DB::table('contract_regions')->value('region_id');

        $summary = [
            'vendor_name'       => $data['vendor_name'],
            'tin_number'        => $data['tin_number'] ?? null,
            'occurrence_count'  => (int) $data['occurrence_count'],
            'total_spend'       => (float) $data['total_spend'],
            'period_start'      => $data['period_start'],
            'period_end'        => $data['period_end'],
            'forwarded_by_name' => $data['forwarded_by_name'] ?? null,
            'expense_items'     => $data['expense_items'] ?? [],
        ];

        $contract = Contract::create([
            'category_id'                => $category->category_id,
            'approval_status_id'         => $draftApproval->approval_status_id,
            'workflow_status_id'         => null,
            'region_id'                  => $regionId,
            'execution_required'         => true,
            'bp_name'                    => $data['vendor_name'],
            'item_code'                  => 'SERMS-REC',
            'sbu_number'                 => 'SERMS',
            'serial_number'              => 'SERMS-' . strtoupper(substr(md5((string) microtime(true)), 0, 8)),
            'description'                => $data['service_description'],
            'contract_value'             => (float) $data['total_spend'],
            'start_date'                 => now()->toDateString(),
            'end_date'                   => now()->addYear()->toDateString(),
            'created_by'                 => $data['forwarded_by'] ?? null,
            'source_system'              => 'SERMS',
            'source_reference_id'        => $data['source_reference_id'] ?? null,
            'supporting_expense_summary' => $summary,
        ]);

        try {
            SyncContractToMeilisearch::dispatch((int) $contract->getKey());
        } catch (Throwable $e) {
            Log::warning('Meilisearch sync skipped after SERMS draft creation: ' . $e->getMessage());
        }

        try {
            app(NotificationService::class)->push(
                (int) $contract->contract_id,
                'serms_contract_draft',
                "SERMS forwarded recurring expenses ({$data['occurrence_count']}x) and created draft {$contract->contract_code} for {$data['vendor_name']}.",
                'Employee,Sales,Manager,Admin',
                $contract->created_by ? (int) $contract->created_by : null
            );
        } catch (Throwable $e) {
            Log::warning('Notification push skipped after SERMS draft creation: ' . $e->getMessage());
        }

        return response()->json([
            'data' => [
                'contract_id'                => $contract->contract_id,
                'contract_code'              => $contract->contract_code,
                'client_name'                => $contract->bp_name,
                'contract_value'             => (float) $contract->contract_value,
                'source_system'              => $contract->source_system,
                'source_reference_id'        => $contract->source_reference_id,
                'supporting_expense_summary' => $contract->supporting_expense_summary,
                'approval_status'            => $draftApproval->status_name,
                'workflow_status'            => null,
            ],
        ], 201);
    }
}
