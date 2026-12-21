<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Actions\Integrations\SyncPrsProductAction;
use App\Jobs\SyncContractToMeilisearch;
use App\Models\Contract;
use App\Models\ContractApprovalStatus;
use App\Models\ContractCategory;
use App\Models\ContractStatus;
use App\Models\Product;
use App\Services\AuditLogService;
use App\Services\NotificationService;
use App\Services\PrsContractStatusMapper;
use App\Services\VendorSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

final class PrsClosingOutcomeController
{
    public function __invoke(
        Request $request,
        PrsContractStatusMapper $mapper,
        SyncPrsProductAction $productSync,
        NotificationService $notifications,
        AuditLogService $auditLog
    ): JsonResponse {
        $key = (string) (config('services.prs.inbound_key') ?: '');
        $provided = (string) (
            $request->bearerToken()
            ?? $request->header('X-Integration-Secret')
            ?? $request->header('X-Internal-Secret')
            ?? $request->header('X-PRS-Secret')
            ?? ''
        );
        abort_unless($key !== '' && $provided !== '' && hash_equals($key, $provided), 401);

        $validated = $request->validate([
            'event_id'                     => 'nullable|uuid',
            'prs_activity_id'              => 'required_without:activity_id|nullable|integer|min:1',
            'activity_id'                  => 'required_without:prs_activity_id|nullable|integer|min:1',
            'revision'                     => 'nullable|integer|min:1',
            'outcome'                      => 'nullable|string|max:50',
            'prs_status'                   => 'nullable|string|max:50',
            'contract_status'              => 'nullable|string|max:50',
            'contract_id'                  => 'nullable|integer|min:1',
            'contract_code'                => 'nullable|string|max:64',
            'remarks'                      => 'nullable|string|max:2000',
            'rejection_reason'             => 'nullable|string|max:2000',
            'sbsi_branch'                  => 'nullable|string|max:255',
            'region'                       => 'nullable|string|max:100',
            'category'                     => 'nullable|string|max:255',
            'start_date'                   => 'nullable|date',
            'end_date'                     => 'nullable|date|after_or_equal:start_date',
            'description'                  => 'nullable|string|max:2000',
            'branch'                       => 'nullable|string|max:255',
            'branch_name'                  => 'nullable|string|max:255',
            'contact_person'               => 'nullable|string|max:255',
            'activity_date'                => 'nullable|date',
            'institution_name'             => 'nullable|string|max:255',
            'clinic_name'                  => 'nullable|string|max:255',
            'bp_name'                      => 'nullable|string|max:255',
            'bp_code'                      => 'nullable|string|max:100',
            'prs_institution_id'           => 'nullable|integer|min:1',
            'prs_branch_id'                => 'nullable|integer|min:1',
            'institution'                  => 'nullable|array',
            'institution.institution_name' => 'nullable|string|max:255',
            'institution.clinic_name'      => 'nullable|string|max:255',
            'institution.bp_code'          => 'nullable|string|max:100',
            'institution.branch'           => 'nullable|string|max:255',
            'institution.branch_name'      => 'nullable|string|max:255',
            'institution.prs_institution_id' => 'nullable|integer|min:1',
            'institution.prs_branch_id'    => 'nullable|integer|min:1',
            'product'                      => 'nullable|array',
            'product.id'                   => 'nullable|integer|min:1',
            'product.prs_product_id'       => 'nullable|integer|min:1',
            'product.product_name'         => 'nullable|string|max:255',
            'product.equipment_name'       => 'nullable|string|max:255',
            'product.product_code'         => 'nullable|string|max:255',
            'product.item_code'            => 'nullable|string|max:255',
            'product.serial_number'        => 'nullable|string|max:255',
            'product.sbu'                  => ['nullable', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_int($value) && ($value < 0 || $value > 255)) {
                    $fail("The {$attribute} must be between 0 and 255.");
                } elseif (is_string($value) && strlen($value) > 20) {
                    $fail("The {$attribute} may not be greater than 20 characters.");
                } elseif (!is_int($value) && !is_string($value) && !is_null($value)) {
                    $fail("The {$attribute} must be an integer or string.");
                } elseif (is_string($value) && is_numeric(trim($value)) && ((float) trim($value) < 0 || (float) trim($value) > 255)) {
                    $fail("The {$attribute} must be between 0 and 255.");
                }
            }],
            'product.sbu_number'           => 'nullable|string|max:20',
            'product.description'          => 'nullable|string|max:2000',
            'product.manufacturer'         => 'nullable|string|max:255',
            'product.brand'                => 'nullable|string|max:255',
            'product.model'                => 'nullable|string|max:255',
            'product.category'             => 'nullable|string|max:255',
            'products'                     => 'nullable|array|max:20',
            'products.*.id'                => 'nullable|integer|min:1',
            'products.*.prs_product_id'    => 'nullable|integer|min:1',
            'products.*.product_name'      => 'nullable|string|max:255',
            'products.*.equipment_name'    => 'nullable|string|max:255',
            'products.*.product_code'      => 'nullable|string|max:255',
            'products.*.item_code'         => 'nullable|string|max:255',
            'products.*.serial_number'     => 'nullable|string|max:255',
            'products.*.sbu'               => ['nullable', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_int($value) && ($value < 0 || $value > 255)) {
                    $fail("The {$attribute} must be between 0 and 255.");
                } elseif (is_string($value) && strlen($value) > 20) {
                    $fail("The {$attribute} may not be greater than 20 characters.");
                } elseif (!is_int($value) && !is_string($value) && !is_null($value)) {
                    $fail("The {$attribute} must be an integer or string.");
                } elseif (is_string($value) && is_numeric(trim($value)) && ((float) trim($value) < 0 || (float) trim($value) > 255)) {
                    $fail("The {$attribute} must be between 0 and 255.");
                }
            }],
            'products.*.sbu_number'        => 'nullable|string|max:20',
            'products.*.description'       => 'nullable|string|max:2000',
            'products.*.manufacturer'      => 'nullable|string|max:255',
            'products.*.brand'             => 'nullable|string|max:255',
            'products.*.model'             => 'nullable|string|max:255',
            'products.*.category'          => 'nullable|string|max:255',
            'equipment_items'              => 'nullable|array|max:20',
            'equipment_items.*.equipment_name' => 'nullable|string|max:255',
            'equipment_items.*.product_name'   => 'nullable|string|max:255',
            'equipment_items.*.product_code'   => 'nullable|string|max:255',
            'equipment_items.*.item_code'      => 'nullable|string|max:255',
            'equipment_items.*.serial_number'  => 'nullable|string|max:255',
            'equipment_items.*.sbu'            => ['nullable', function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_int($value) && ($value < 0 || $value > 255)) {
                    $fail("The {$attribute} must be between 0 and 255.");
                } elseif (is_string($value) && strlen($value) > 20) {
                    $fail("The {$attribute} may not be greater than 20 characters.");
                } elseif (!is_int($value) && !is_string($value) && !is_null($value)) {
                    $fail("The {$attribute} must be an integer or string.");
                } elseif (is_string($value) && is_numeric(trim($value)) && ((float) trim($value) < 0 || (float) trim($value) > 255)) {
                    $fail("The {$attribute} must be between 0 and 255.");
                }
            }],
            'equipment_items.*.sbu_number'     => 'nullable|string|max:20',
            'equipment_items.*.brand'          => 'nullable|string|max:255',
            'equipment_items.*.model'          => 'nullable|string|max:255',
            'equipment_items.*.manufacturer'   => 'nullable|string|max:255',
        ]);

        $prsActivityId = (int) ($validated['prs_activity_id'] ?? $validated['activity_id']);
        $revision = (int) ($validated['revision'] ?? 1);
        $eventId = (string) ($validated['event_id'] ?? Str::uuid());
        $rawStatus = $validated['prs_status'] ?? $validated['contract_status'] ?? null;
        $rawOutcome = $validated['outcome'] ?? null;

        if ($rawStatus === null && $rawOutcome === null) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors'  => ['outcome' => ['Either outcome or prs_status is required.']],
            ], 422);
        }

        if ($rawOutcome !== null && !in_array($rawOutcome, ['Won', 'Loss', 'Follow-up'], true) && $rawStatus === null) {
            return response()->json([
                'message' => 'The given data was invalid.',
                'errors'  => ['outcome' => ['The selected outcome is invalid.']],
            ], 422);
        }

        $mapped = $mapper->map($rawStatus, $rawOutcome);

        $existingByEvent = DB::table('prs_closing_events')->where('event_id', $eventId)->first();
        if ($existingByEvent) {
            $same = (int) $existingByEvent->prs_activity_id === $prsActivityId
                && (int) $existingByEvent->revision === $revision
                && $existingByEvent->outcome === $mapped['outcome'];
            abort_unless($same, 409, 'The event ID or activity revision is already in use.');

            return response()->json([
                'data' => [
                    'event_id'        => $eventId,
                    'prs_activity_id' => $prsActivityId,
                    'revision'        => $revision,
                    'outcome'         => $mapped['outcome'],
                    'contract_id'     => $existingByEvent->contract_id,
                    'duplicate'       => true,
                ],
            ], 200);
        }

        $existingByRevision = DB::table('prs_closing_events')
            ->where('prs_activity_id', $prsActivityId)
            ->where('revision', $revision)
            ->first();

        if ($existingByRevision) {
            abort_unless(
                $existingByRevision->outcome === $mapped['outcome'],
                409,
                'The event ID or activity revision is already in use.'
            );

            return response()->json([
                'data' => [
                    'event_id'        => $existingByRevision->event_id,
                    'prs_activity_id' => $prsActivityId,
                    'revision'        => $revision,
                    'outcome'         => $mapped['outcome'],
                    'contract_id'     => $existingByRevision->contract_id,
                    'duplicate'       => true,
                ],
            ], 200);
        }

        $highestRevision = (int) (DB::table('prs_closing_events')
            ->where('prs_activity_id', $prsActivityId)
            ->max('revision') ?? 0);
        $isLatestRevision = $revision > $highestRevision;

        $contract = $this->resolveContract($validated, $prsActivityId);
        $createdNewContract = false;
        $institution = $this->resolveInstitution($validated);

        if ($isLatestRevision) {
            if ($contract !== null) {
                $this->applyMappedStatusToContract($contract, $mapped, $validated, $productSync, $auditLog);
            } elseif ($institution['institution_name'] !== '') {
                $contract = $this->createContractFromHandoff($prsActivityId, $mapped, $validated, $institution, $productSync, $auditLog);
                $createdNewContract = true;
            }
        }

        DB::table('prs_closing_events')->insert([
            'event_id'               => $eventId,
            'prs_activity_id'        => $prsActivityId,
            'revision'               => $revision,
            'outcome'                => $mapped['outcome'],
            'prs_status'             => $mapped['prs_status'],
            'mapped_approval_status' => $mapped['approval_status'],
            'mapped_workflow_status' => $mapped['workflow_status'],
            'contract_id'            => $contract?->contract_id,
            'payload'                => json_encode($validated),
            'processed_at'           => now(),
            'created_at'             => now(),
        ]);

        if ($isLatestRevision) {
            $effectiveStatus = $createdNewContract
                ? 'Draft'
                : ($contract?->approvalStatus?->status_name ?? $mapped['approval_status']);
            $this->dispatchNotifications($contract, $prsActivityId, [...$mapped, 'approval_status' => $effectiveStatus], $createdNewContract, $notifications);
            if ($contract !== null) {
                try {
                    SyncContractToMeilisearch::dispatch((int) $contract->getKey());
                } catch (Throwable $e) {
                    Log::warning('Meilisearch sync skipped after PRS status update: ' . $e->getMessage());
                }
            }
        }

        $contract?->load(['approvalStatus', 'workflowStatus']);
        $responseApproval = $contract?->approvalStatus?->status_name ?? $mapped['approval_status'];
        $responseWorkflow = $contract?->workflowStatus?->status_name ?? ($createdNewContract ? null : $mapped['workflow_status']);

        $equipmentItems = is_array($contract?->equipment_items) ? array_values($contract->equipment_items) : [];

        return response()->json([
            'data' => [
                'event_id'               => $eventId,
                'prs_activity_id'        => $prsActivityId,
                'revision'               => $revision,
                'outcome'                => $mapped['outcome'],
                'mapped_approval_status' => $responseApproval,
                'mapped_workflow_status' => $responseWorkflow,
                'contract_id'            => $contract?->contract_id,
                'contract_code'          => $contract?->contract_code,
                'created_contract'       => $createdNewContract,
                'products_count'         => count($equipmentItems),
                'equipment_items'        => $equipmentItems,
            ],
        ], 201);
    }

    /**
     * @param array<string, mixed> $validated
     */
    private function resolveContract(array $validated, int $prsActivityId): ?Contract
    {
        if (!empty($validated['contract_id'])) {
            $found = Contract::find((int) $validated['contract_id']);
            if ($found) {
                return $found;
            }
        }
        if (!empty($validated['contract_code'])) {
            $found = Contract::where('contract_code', $validated['contract_code'])->first();
            if ($found) {
                return $found;
            }
        }

        return Contract::where('prs_activity_id', $prsActivityId)->first();
    }

    /**
     * @param array{prs_status: string, outcome: string, approval_status: string, workflow_status: ?string} $mapped
     * @param array<string, mixed> $validated
     */
    private function applyMappedStatusToContract(
        Contract $contract,
        array $mapped,
        array $validated,
        SyncPrsProductAction $productSync,
        AuditLogService $auditLog
    ): void {
        $oldData = $contract->toArray();
        $isDraft = $contract->approvalStatus?->status_name === 'Draft';
        $updates = [
            'prs_activity_id' => $contract->prs_activity_id ?? (int) ($validated['prs_activity_id'] ?? $validated['activity_id']),
        ];

        if ($isDraft) {
            $bundle = $this->syncAndFormatProducts($this->extractProductInputs($validated), $productSync);
            if ($bundle['equipment_items'] !== []) {
                $updates['equipment_items'] = $bundle['equipment_items'];
                $updates['product_id'] = $bundle['primary']?->id ?? $contract->product_id;
                $updates['product_snapshot'] = $bundle['snapshot'];
                $updates['equipment_name'] = $bundle['equipment_items'][0]['equipment_name'] ?? $contract->equipment_name;
                $updates['brand'] = $bundle['equipment_items'][0]['brand'] ?? $contract->brand;
                $updates['model'] = $bundle['equipment_items'][0]['model'] ?? $contract->model;
                if ($bundle['primary'] !== null) {
                    $updates['item_code'] = $bundle['primary']->item_code;
                    $updates['sbu_number'] = $bundle['primary']->sbu_number;
                }
            }
        } else {
            $approvalStatus = ContractApprovalStatus::firstOrCreate(['status_name' => $mapped['approval_status']]);
            $updates['approval_status_id'] = $approvalStatus->approval_status_id;

            if ($mapped['workflow_status'] !== null) {
                $workflowStatusId = ContractStatus::where('status_name', $mapped['workflow_status'])->value('status_id');
                if ($workflowStatusId) {
                    $updates['workflow_status_id'] = $workflowStatusId;
                }
            } else {
                $updates['workflow_status_id'] = null;
            }

            if ($mapped['approval_status'] === 'Approved') {
                $updates['rejection_reason'] = null;
                $updates['internal_approved_at'] = $contract->internal_approved_at ?? now();
            } elseif ($mapped['approval_status'] === 'Rejected') {
                $updates['rejection_reason'] = $validated['rejection_reason'] ?? $validated['remarks'] ?? 'Marked as Loss/Rejected by PRS.';
                $updates['notify_manager_count'] = 0;
            }
        }

        $contract->update($updates);

        // Intentionally do NOT dispatch NotifyPrsOfContractUpdateJob here:
        // this update originated from PRS (loop guard).
        $auditLog->log(
            'prs_status_synced',
            'Contract',
            (int) $contract->contract_id,
            null,
            $oldData,
            $contract->fresh()->toArray(),
            'PRS Integration'
        );
    }

    private function resolveExistingCategory(?string $requestedName): ContractCategory
    {
        $clean = trim((string) ($requestedName ?? ''));
        if ($clean !== '') {
            $matched = ContractCategory::where('is_active', true)
                ->whereRaw('LOWER(category_name) = ?', [strtolower($clean)])
                ->first();
            if ($matched) {
                return $matched;
            }
        }

        return ContractCategory::where('category_name', 'Equipment Lease')->first()
            ?? ContractCategory::where('is_active', true)->orderBy('category_id')->first()
            ?? ContractCategory::firstOrCreate(['category_name' => 'Equipment Lease']);
    }

    /**
     * @param array{prs_status: string, outcome: string, approval_status: string, workflow_status: ?string} $mapped
     * @param array<string, mixed> $validated
     * @param array{institution_name: string, prs_institution_id: ?int, prs_branch_id: ?int, sbsi_branch: string} $institution
     */
    private function createContractFromHandoff(
        int $prsActivityId,
        array $mapped,
        array $validated,
        array $institution,
        SyncPrsProductAction $productSync,
        AuditLogService $auditLog
    ): Contract {
        $category = $this->resolveExistingCategory($validated['category'] ?? null);
        $draftStatus = ContractApprovalStatus::firstOrCreate(['status_name' => 'Draft']);

        $regionName = $validated['region'] ?? 'Luzon';
        $regionId = DB::table('contract_regions')->where('region_name', $regionName)->value('region_id')
            ?? DB::table('contract_regions')->value('region_id');

        $bundle = $this->syncAndFormatProducts($this->extractProductInputs($validated), $productSync);
        $product = $bundle['primary'];
        $productInput = $bundle['primary_input'];
        $equipmentItems = $bundle['equipment_items'];

        $serialNumber = $productInput['serial_number'] ?? $product?->serial_number ?? ('PRS-ACT-' . $prsActivityId);
        if (Contract::where('serial_number', $serialNumber)->exists()) {
            $serialNumber .= '-' . strtoupper(substr(md5((string) microtime(true)), 0, 4));
        }

        $sbuNumber = $product?->sbu_number
            ?? Product::formatSbuNumber($productInput['sbu_number'] ?? $productInput['sbu'] ?? 1);

        $firstEquip = $equipmentItems[0] ?? null;
        $productNames = array_values(array_filter(array_map(
            static fn (array $item): string => trim((string) ($item['equipment_name'] ?? '')),
            $equipmentItems
        )));
        $defaultDescription = count($productNames) > 1
            ? sprintf('%d products: %s', count($productNames), implode(', ', $productNames))
            : ($productInput['description'] ?? $product?->description ?? "PRS Closing Activity #{$prsActivityId}");

        $contract = Contract::create([
            'category_id'        => $category->category_id,
            'approval_status_id' => $draftStatus->approval_status_id,
            'workflow_status_id' => null,
            'region_id'          => $regionId,
            'execution_required' => true,
            'prs_activity_id'    => $prsActivityId,
            'source_system'      => 'PRS',
            'source_reference_id' => (string) $prsActivityId,
            'product_id'         => $product?->id,
            'product_snapshot'   => $bundle['snapshot'],
            'prs_institution_id' => $institution['prs_institution_id'],
            'prs_branch_id'      => $institution['prs_branch_id'],
            'bp_name'            => $institution['institution_name'],
            'item_code'          => $product?->item_code ?? ($productInput['product_code'] ?? $productInput['item_code'] ?? 'ITM-PRS'),
            'sbu_number'         => $sbuNumber,
            'serial_number'      => $serialNumber,
            'description'        => trim((string) ($validated['description'] ?? '')) ?: $defaultDescription,
            'equipment_name'     => $firstEquip['equipment_name'] ?? $product?->product_name ?? ($productInput['product_name'] ?? null),
            'brand'              => $firstEquip['brand'] ?? $product?->brand ?? $product?->manufacturer ?? ($productInput['brand'] ?? null),
            'model'              => $firstEquip['model'] ?? $product?->model ?? ($productInput['model'] ?? null),
            'equipment_items'    => $equipmentItems !== [] ? $equipmentItems : null,
            'sbsi_branch'        => $institution['sbsi_branch'],
            'start_date'         => $validated['start_date'] ?? now()->toDateString(),
            'end_date'           => $validated['end_date'] ?? now()->addYear()->toDateString(),
        ]);

        app(VendorSyncService::class)->syncContractVendor(
            (int) $contract->contract_id,
            $institution['institution_name'],
            null,
            true
        );

        $auditLog->log(
            'created_from_prs',
            'Contract',
            (int) $contract->contract_id,
            null,
            [],
            $contract->toArray(),
            'PRS Integration'
        );

        return $contract;
    }

    /**
     * @param array<string, mixed> $validated
     * @return array{institution_name: string, prs_institution_id: ?int, prs_branch_id: ?int, sbsi_branch: string}
     */
    private function resolveInstitution(array $validated): array
    {
        $inst = is_array($validated['institution'] ?? null) ? $validated['institution'] : [];
        $name = trim((string) (
            $inst['institution_name']
            ?? $inst['clinic_name']
            ?? $validated['institution_name']
            ?? $validated['clinic_name']
            ?? $validated['bp_name']
            ?? ''
        ));
        $branch = trim((string) (
            $validated['sbsi_branch']
            ?? $inst['branch_name']
            ?? $inst['branch']
            ?? $validated['branch_name']
            ?? $validated['branch']
            ?? 'Main Office'
        ));

        return [
            'institution_name'   => $name,
            'prs_institution_id' => isset($inst['prs_institution_id']) ? (int) $inst['prs_institution_id'] : (isset($validated['prs_institution_id']) ? (int) $validated['prs_institution_id'] : null),
            'prs_branch_id'      => isset($inst['prs_branch_id']) ? (int) $inst['prs_branch_id'] : (isset($validated['prs_branch_id']) ? (int) $validated['prs_branch_id'] : null),
            'sbsi_branch'        => $branch !== '' ? $branch : 'Main Office',
        ];
    }

    /**
     * Collects single `product`, `products[]`, and `equipment_items[]` uniformly without duplicates.
     *
     * @param array<string, mixed> $validated
     * @return array<int, array<string, mixed>>
     */
    private function extractProductInputs(array $validated): array
    {
        $rawList = [];
        if (!empty($validated['products']) && is_array($validated['products'])) {
            array_push($rawList, ...$validated['products']);
        }
        if (!empty($validated['equipment_items']) && is_array($validated['equipment_items'])) {
            array_push($rawList, ...$validated['equipment_items']);
        }
        if (!empty($validated['product']) && is_array($validated['product'])) {
            $rawList[] = $validated['product'];
        }

        $normalized = [];
        $seen = [];

        foreach ($rawList as $item) {
            if (!is_array($item)) {
                continue;
            }
            $name = trim((string) ($item['product_name'] ?? $item['equipment_name'] ?? ''));
            $code = trim((string) ($item['product_code'] ?? $item['item_code'] ?? ''));
            $brand = trim((string) ($item['brand'] ?? $item['manufacturer'] ?? ''));
            $model = trim((string) ($item['model'] ?? ''));
            $serial = trim((string) ($item['serial_number'] ?? ''));

            if ($name === '' && $code === '' && $brand === '' && $model === '') {
                continue;
            }

            if ($name !== '' && empty($item['product_name'])) {
                $item['product_name'] = $name;
            }
            if ($code !== '' && empty($item['product_code'])) {
                $item['product_code'] = $code;
            }

            $dedupeKey = strtolower(implode('|', [
                (string) ($item['prs_product_id'] ?? $item['id'] ?? ''),
                $code,
                $serial,
                $name,
                $brand,
                $model,
            ]));
            if (isset($seen[$dedupeKey])) {
                continue;
            }
            $seen[$dedupeKey] = true;
            $normalized[] = $item;
        }

        return $normalized;
    }

    /**
     * @param array<int, array<string, mixed>> $productInputs
     * @return array{primary: ?Product, primary_input: array<string, mixed>, equipment_items: array<int, array<string, ?string>>, snapshot: ?array<string, mixed>}
     */
    private function syncAndFormatProducts(array $productInputs, SyncPrsProductAction $productSync): array
    {
        $primary = null;
        $primaryInput = $productInputs[0] ?? [];
        $equipmentItems = [];
        $snapshots = [];

        foreach ($productInputs as $item) {
            $synced = !empty($item['product_name']) ? $productSync->upsert($item) : null;
            if ($primary === null && $synced !== null) {
                $primary = $synced;
            }

            $equipName = trim((string) ($synced?->product_name ?? ($item['product_name'] ?? $item['equipment_name'] ?? '')));
            $brand = trim((string) ($synced?->brand ?? $synced?->manufacturer ?? ($item['brand'] ?? $item['manufacturer'] ?? '')));
            $model = trim((string) ($synced?->model ?? ($item['model'] ?? '')));

            $itemCode = trim((string) ($synced?->item_code ?? ($item['item_code'] ?? $item['product_code'] ?? '')));
            $description = trim((string) ($synced?->description ?? ($item['description'] ?? $equipName)));
            $serialNumber = trim((string) ($synced?->serial_number ?? ($item['serial_number'] ?? '')));
            $sbuNumber = trim((string) ($synced?->sbu_number ?: ($item['sbu_number'] ?? (\App\Models\Product::formatSbuNumber($synced?->sbu ?? $item['sbu'] ?? null)))));
            $lockedFields = [];
            if ($itemCode !== '') $lockedFields[] = 'item_code';
            if ($description !== '') $lockedFields[] = 'description';
            if ($serialNumber !== '') $lockedFields[] = 'serial_number';
            if ($sbuNumber !== '') $lockedFields[] = 'sbu_number';
            if ($equipName !== '') $lockedFields[] = 'equipment_name';
            if ($brand !== '') $lockedFields[] = 'brand';
            if ($model !== '') $lockedFields[] = 'model';

            $equipmentItems[] = [
                'product_id'     => $synced?->id,
                'item_code'      => $itemCode !== '' ? $itemCode : null,
                'description'    => $description !== '' ? $description : null,
                'serial_number'  => $serialNumber !== '' ? $serialNumber : null,
                'sbu_number'     => $sbuNumber !== '' ? $sbuNumber : null,
                'equipment_name' => $equipName !== '' ? $equipName : null,
                'brand'          => $brand !== '' ? $brand : null,
                'model'          => $model !== '' ? $model : null,
                'from_prs'       => true,
                'locked_fields'  => $lockedFields,
            ];

            if ($synced !== null) {
                $snapshots[] = $synced->toPrsProductPayload();
            } else {
                $snapshots[] = array_filter([
                    'product_name'  => $equipName !== '' ? $equipName : null,
                    'product_code'  => $item['product_code'] ?? $item['item_code'] ?? null,
                    'serial_number' => $item['serial_number'] ?? null,
                    'brand'         => $brand !== '' ? $brand : null,
                    'model'         => $model !== '' ? $model : null,
                ], static fn ($v): bool => $v !== null && $v !== '');
            }
        }

        $snapshot = match (count($snapshots)) {
            0 => null,
            1 => $snapshots[0],
            default => [
                'primary'  => $snapshots[0],
                'products' => $snapshots,
            ],
        };

        return [
            'primary'         => $primary,
            'primary_input'   => $primaryInput,
            'equipment_items' => $equipmentItems,
            'snapshot'        => $snapshot,
        ];
    }

    /**
     * @param array{prs_status: string, outcome: string, approval_status: string, workflow_status: ?string} $mapped
     */
    private function dispatchNotifications(
        ?Contract $contract,
        int $prsActivityId,
        array $mapped,
        bool $createdNewContract,
        NotificationService $notifications
    ): void {
        try {
            $label = $contract?->contract_code ?? "PRS Activity #{$prsActivityId}";
            $message = $createdNewContract
                ? "PRS Closing Activity #{$prsActivityId} created draft contract {$label} for review."
                : "PRS updated {$label} status to {$mapped['approval_status']} ({$mapped['prs_status']}).";

            $notifications->push(
                $contract?->contract_id ? (int) $contract->contract_id : null,
                $createdNewContract ? 'prs_draft_created' : 'prs_status_updated',
                $message,
                $createdNewContract ? 'Sales,Employee,Manager,Admin' : 'Manager,Admin',
                $contract?->created_by ? (int) $contract->created_by : null
            );
        } catch (Throwable $e) {
            Log::warning('Failed to push PRS status sync notification: ' . $e->getMessage());
        }
    }
}
