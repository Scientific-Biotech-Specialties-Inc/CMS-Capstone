<?php

namespace App\Http\Controllers;

use App\Models\Contract;
use App\Models\ContractCategory;
use App\Models\ContractStatus;
use App\Models\ContractApprovalStatus;
use App\Models\ContractRegion;
use App\Models\ApprovalInstance;
use App\Models\WorkflowStepRole;
use App\Services\AuditLogService;
use App\Services\ApprovalEngineService;
use App\Services\RealtimeEventPublisher;
use App\Jobs\SyncContractToMeilisearch;
use App\Jobs\RemoveContractFromMeilisearch;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ContractController extends Controller
{
    protected AuditLogService $auditLogService;
    protected \App\Services\AuthService $authService;
    protected ApprovalEngineService $approvalEngine;

    public function __construct(
        AuditLogService $auditLogService,
        \App\Services\AuthService $authService,
        ApprovalEngineService $approvalEngine
    ) {
        $this->auditLogService = $auditLogService;
        $this->authService = $authService;
        $this->approvalEngine = $approvalEngine;
    }

    private static function normalizeEquipmentItemsPayload(mixed $rawItems, bool $enforcePrs = true): ?array
    {
        if (!is_array($rawItems)) {
            return null;
        }

        $items = [];
        foreach ($rawItems as $row) {
            if (!is_array($row)) {
                continue;
            }
            $productIdRaw = $row['product_id'] ?? $row['productId'] ?? null;
            $productId = (is_numeric($productIdRaw) && (int) $productIdRaw > 0) ? (int) $productIdRaw : null;
            $itemCode = trim((string) ($row['item_code'] ?? $row['itemCode'] ?? ''));
            $description = trim((string) ($row['description'] ?? ''));
            $serialNumber = trim((string) ($row['serial_number'] ?? $row['serialNo'] ?? ''));
            $sbuNumber = trim((string) ($row['sbu_number'] ?? $row['sbuNumber'] ?? ''));
            $name = trim((string) ($row['equipment_name'] ?? $row['equipmentName'] ?? ''));
            $brand = trim((string) ($row['brand'] ?? ''));
            $model = trim((string) ($row['model'] ?? ''));
            $fromPrs = (bool) ($row['from_prs'] ?? $row['fromPrs'] ?? ($productId !== null));
            $lockedFields = [];

            if ($enforcePrs && $productId !== null) {
                $product = \App\Models\Product::query()->find($productId);
                if ($product) {
                    $fromPrs = true;
                    $prsMap = [
                        'item_code'      => trim((string) ($product->item_code ?? '')),
                        'sbu_number'     => trim((string) ($product->sbu_number ?: \App\Models\Product::formatSbuNumber($product->sbu))),
                        'description'    => trim((string) ($product->description ?: $product->product_name)),
                        'serial_number'  => trim((string) ($product->serial_number ?? '')),
                        'equipment_name' => trim((string) ($product->product_name ?? '')),
                        'brand'          => trim((string) ($product->brand ?? $product->manufacturer ?? '')),
                        'model'          => trim((string) ($product->model ?? '')),
                    ];
                    if ($prsMap['item_code'] !== '') {
                        $itemCode = $prsMap['item_code'];
                        $lockedFields[] = 'item_code';
                    }
                    if ($prsMap['description'] !== '') {
                        $description = $prsMap['description'];
                        $lockedFields[] = 'description';
                    }
                    if ($prsMap['serial_number'] !== '') {
                        $serialNumber = $prsMap['serial_number'];
                        $lockedFields[] = 'serial_number';
                    }
                    if ($prsMap['sbu_number'] !== '') {
                        $sbuNumber = $prsMap['sbu_number'];
                        $lockedFields[] = 'sbu_number';
                    }
                    if ($prsMap['equipment_name'] !== '') {
                        $name = $prsMap['equipment_name'];
                        $lockedFields[] = 'equipment_name';
                    }
                    if ($prsMap['brand'] !== '') {
                        $brand = $prsMap['brand'];
                        $lockedFields[] = 'brand';
                    }
                    if ($prsMap['model'] !== '') {
                        $model = $prsMap['model'];
                        $lockedFields[] = 'model';
                    }
                }
            }

            if ($productId === null && $itemCode === '' && $description === '' && $serialNumber === '' && $sbuNumber === '' && $name === '' && $brand === '' && $model === '') {
                continue;
            }

            $items[] = [
                'product_id'     => $productId,
                'item_code'      => $itemCode !== '' ? $itemCode : null,
                'description'    => $description !== '' ? $description : null,
                'serial_number'  => $serialNumber !== '' ? $serialNumber : null,
                'sbu_number'     => $sbuNumber !== '' ? $sbuNumber : null,
                'equipment_name' => $name !== '' ? $name : null,
                'brand'          => $brand !== '' ? $brand : null,
                'model'          => $model !== '' ? $model : null,
                'from_prs'       => $fromPrs,
                'locked_fields'  => $lockedFields,
            ];
        }

        return $items;
    }

    public static function formatContract(Contract $contract): array
    {
        $equipmentItems = is_array($contract->equipment_items) && count($contract->equipment_items) > 0
            ? array_values($contract->equipment_items)
            : (($contract->equipment_name || $contract->brand || $contract->model || $contract->item_code)
                ? [[
                    'product_id'     => $contract->product_id,
                    'item_code'      => $contract->item_code,
                    'description'    => $contract->description,
                    'serial_number'  => $contract->serial_number,
                    'sbu_number'     => $contract->sbu_number,
                    'equipment_name' => $contract->equipment_name,
                    'brand'          => $contract->brand,
                    'model'          => $contract->model,
                    'from_prs'       => $contract->product_id !== null,
                ]]
                : []);

        return [
            'contract_id'     => $contract->contract_code ?? (string) $contract->contract_id,
            'contract_db_id'  => $contract->contract_id,
            'contract_code'   => $contract->contract_code,
            'bp_name'         => $contract->bp_name,
            'category'        => $contract->category?->category_name,
            'has_category_workflow' => $contract->category
                ? (bool) ($contract->category->getAttribute('has_active_workflow') ?? $contract->category->activeWorkflow()->exists())
                : false,
            'approval_status' => $contract->approvalStatus?->status_name,
            'has_pending_approval_workflow' => $contract->has_pending_approval_workflow ?? $contract->pendingApprovalInstances()->exists(),
            'workflow_status' => $contract->workflowStatus?->status_name,
            'item_code'       => $contract->item_code,
            'description'     => $contract->description,
            'serial_number'   => $contract->serial_number,
            'sbu_number'      => $contract->sbu_number,
            'sbsi_branch'     => $contract->sbsi_branch,
            'equipment_name'  => $contract->equipment_name,
            'brand'           => $contract->brand,
            'model'           => $contract->model,
            'equipment_items' => $equipmentItems,
            'region'          => $contract->region?->region_name,
            'rejection_reason' => $contract->rejection_reason,
            'start_date'                 => $contract->start_date?->toDateString(),
            'end_date'                   => $contract->end_date?->toDateString(),
            'contract_value'             => $contract->contract_value !== null ? (float) $contract->contract_value : null,
            'lifecycle_status'           => $contract->lifecycle_status,
            'is_expired_readonly'        => $contract->isExpiredReadOnly(),
            'execution_required'         => $contract->execution_required,
            'created_by'                 => $contract->created_by,
            'creator_name'               => $contract->creator_name ?? ($contract->source_system === 'PRS' ? 'PRS Employee' : null),
            'prs_activity_id'            => $contract->prs_activity_id,
            'product_id'                 => $contract->product_id,
            'product_snapshot'           => $contract->product_snapshot,
            'prs_institution_id'         => $contract->prs_institution_id,
            'prs_branch_id'              => $contract->prs_branch_id,
            'prs_closing_outcome'        => $contract->getAttribute('prs_closing_outcome'),
            'source_system'              => $contract->source_system,
            'source_reference_id'        => $contract->source_reference_id,
            'supporting_expense_summary' => $contract->supporting_expense_summary,
            'created_at'                 => $contract->created_at?->toISOString(),
            'signed_document_id'         => $contract->signed_document_id,
            'notarized_document_id'      => $contract->notarized_document_id,
            'is_legally_binding'         => !empty($contract->signed_document_id),
            'documents'        => ($contract->relationLoaded('documents') ? $contract->documents : collect())
                ->reject(fn ($d) => ($d->doc_category === 'signed' && (string) $d->getKey() !== $contract->signed_document_id)
                    || ($d->doc_category === 'notarized' && (string) $d->getKey() !== $contract->notarized_document_id))
                ->sortByDesc(fn ($d) => (string) $d->getKey() === $contract->signed_document_id)
                ->map(fn ($d) => [
                'document_id'  => (string) ($d->document_id ?? $d->_id),
                'file_name'    => $d->file_name,
                'file_type'    => $d->file_type,
                'file_size'    => $d->file_size,
                'document_url' => $d->document_url,
                'file_available' => $d->hasFileOnDisk(),
                'file_status'  => $d->file_status,
                'doc_category' => $d->doc_category,
                'replaces_document_id' => $d->replaces_document_id,
                'has_editor_html' => !empty($d->editor_html),
                'is_current_draft' => !$contract->signed_document_id && (string) $d->getKey() === $contract->execution_draft_id,
                'is_primary' => (string) $d->getKey() === $contract->signed_document_id,
                'signer_name' => (string) $d->getKey() === $contract->signed_document_id
                    ? ($d->signature_evidence['signer_name'] ?? null) : null,
                'content_sha256' => $d->content_sha256,
                'signature_algorithm' => $d->signature_algorithm,
            ])->values(),
        ];
    }

    public function index(Request $request)
    {
        $query = Contract::with([
            'documents',
            'category' => fn ($q) => $q->withExists('activeWorkflow as has_active_workflow'),
            'approvalStatus',
            'workflowStatus',
            'region',
        ])->withExists('pendingApprovalInstances as has_pending_approval_workflow');

        if ($request->has('search') && !empty($request->search)) {
            // Bound the term length: unbounded LIKE patterns are a cheap DoS vector.
            $search = mb_substr((string) $request->search, 0, 255);
            $query->where(function($q) use ($search) {
                $q->where('bp_name', 'like', $search . '%')
                  ->orWhere('item_code', 'like', $search . '%')
                  ->orWhere('contract_id', 'like', $search . '%')
                  ->orWhere('contract_code', 'like', $search . '%');
            });
        }

        if ($request->has('category') && !empty($request->category)) {
            $category = $request->category;
            $query->whereHas('category', function($q) use ($category) {
                $q->where('category_name', $category);
            });
        }

        if ($request->has('region') && !empty($request->region)) {
            $region = $request->region;
            $query->whereHas('region', function($q) use ($region) {
                $q->where('region_name', $region);
            });
        }

        if ($request->has('status') && !empty($request->status)) {
            $status = $request->status;
            $query->where(function($q) use ($status) {
                $q->whereHas('approvalStatus', function($sq) use ($status) {
                    $sq->where('status_name', $status);
                })->orWhereHas('workflowStatus', function($sq) use ($status) {
                    $sq->where('status_name', $status);
                });
            });
        }

        if ($request->has('lifecycle_status') && !empty($request->lifecycle_status)) {
            $lifecycle = $request->lifecycle_status;
            $today = now()->toDateString();
            $thirtyDaysFromNow = now()->addDays(30)->toDateString();
            if ($lifecycle === 'active') {
                $query->dateMonitored()
                      ->where(function($q) use ($thirtyDaysFromNow) {
                          $q->whereNull('end_date')
                            ->orWhere('end_date', '>', $thirtyDaysFromNow);
                      });
            } elseif ($lifecycle === 'inactive') {
                $query->where(function($q) {
                    $q->whereNull('approval_status_id')
                      ->orWhere('approval_status_id', '!=', 2);
                });
            } elseif ($lifecycle === 'draft') {
                $draftStatusId = ContractApprovalStatus::where('status_name', 'Draft')->value('approval_status_id');
                if ($draftStatusId) {
                    $query->where('approval_status_id', $draftStatusId);
                } else {
                    $query->whereRaw('1 = 0');
                }
            } elseif ($lifecycle === 'pending_execution') {
                $query->pendingExecution();
            } elseif ($lifecycle === 'expiring') {
                $query->dateMonitored()
                      ->whereBetween('end_date', [$today, $thirtyDaysFromNow]);
            } elseif ($lifecycle === 'expired') {
                $query->dateMonitored()
                      ->where('end_date', '<', $today);
            }
        }

        if ($request->filled('approval_status')) {
            $approvalFilter = $request->approval_status;
            $query->whereHas('approvalStatus', fn ($sq) => $sq->where('status_name', $approvalFilter));
        }

        if ($request->filled('workflow_status')) {
            $workflowFilter = $request->workflow_status;
            $query->whereHas('workflowStatus', fn ($sq) => $sq->where('status_name', $workflowFilter));
        }

        // Sales and Employee (incl. Sales & Marketing dept) see their own contracts + unassigned Draft handoffs
        $role = $request->get('auth_role');
        if (in_array($role, ['Sales', 'Employee'])) {
            $this->applySalesScope($query, $request);
        }

        $sortDir = strtolower((string) $request->query('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $this->applyDefaultContractOrdering($query, $sortDir);

        if ($request->has('paginate') && $request->paginate === 'true') {
            // Cap page size: existing clients send up to 100, so this is the
            // highest value that does not change current behaviour.
            $perPage = max(1, min((int) $request->get('per_page', 10), 100));
            $paginated = $query->paginate($perPage);

            // Calculate stats based on role permissions
            $today = now()->toDateString();
            $thirtyDays = now()->addDays(30)->toDateString();

            $statsQuery = Contract::query();
            if (in_array($role, ['Sales', 'Employee'])) {
                $statsQuery->where('created_by', $request->get('auth_id'));
            }

            $stats = [
                'total'    => (int) (clone $statsQuery)->count(),
                'active'   => (int) (clone $statsQuery)->dateMonitored()->where(function($q) use ($thirtyDays) {
                    $q->whereNull('end_date')->orWhere('end_date', '>', $thirtyDays);
                })->count(),
                'inactive' => (int) (clone $statsQuery)->where(function($q) {
                    $q->whereNull('approval_status_id')->orWhere('approval_status_id', '!=', 2);
                })->count(),
                'pending_execution' => (int) (clone $statsQuery)->pendingExecution()->count(),
                'expiring' => (int) (clone $statsQuery)->dateMonitored()->whereBetween('end_date', [$today, $thirtyDays])->count(),
                'expired'  => (int) (clone $statsQuery)->dateMonitored()->where('end_date', '<', $today)->count(),
            ];

            $contractsCollection = collect($paginated->items());
            
            $userIds = $contractsCollection->pluck('created_by')->filter()->unique()->toArray();
            $users = $this->authService->getUsersBatch($userIds);
            $userMap = collect($users)->keyBy('id');

            $contractsCollection->each(function ($c) use ($userMap) {
                if ($c->created_by && $userMap->has($c->created_by)) {
                    $u = $userMap->get($c->created_by);
                    $c->creator_name = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
                }
            });

            return response()->json([
                'data' => $contractsCollection->map(fn ($c) => $this->formatContract($c))->values(),
                'pagination' => [
                    'total'        => $paginated->total(),
                    'per_page'     => $paginated->perPage(),
                    'current_page' => $paginated->currentPage(),
                    'last_page'    => $paginated->lastPage(),
                ],
                'stats' => $stats
            ]);
        }

        $contracts = $query->get();

        $userIds = $contracts->pluck('created_by')->filter()->unique()->toArray();
        $users = $this->authService->getUsersBatch($userIds);
        $userMap = collect($users)->keyBy('id');

        $contracts->each(function ($c) use ($userMap) {
            if ($c->created_by && $userMap->has($c->created_by)) {
                $u = $userMap->get($c->created_by);
                $c->creator_name = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
            }
        });

        return response()->json([
            'data' => $contracts->map(fn ($c) => $this->formatContract($c))->values(),
        ]);
    }

    private function vendorIsSuspended(string $bpName): bool
    {
        if (Schema::hasTable('business_partners')) {
            $partner = DB::table('business_partners')->where('partner_name', $bpName)->first();
            if ($partner && $partner->status === 'Suspended') {
                return true;
            }
        }

        if (Schema::hasTable('suppliers')) {
            $supplier = DB::table('suppliers')->where('supplier_name', $bpName)->first();
            if ($supplier && $supplier->status === 'Suspended') {
                return true;
            }
        }

        return false;
    }

    private function resolveCategory(string $categoryName): ?ContractCategory
    {
        $clean = trim($categoryName);
        if ($clean === '') {
            return null;
        }

        $matched = ContractCategory::where('is_active', true)
            ->whereRaw('LOWER(TRIM(category_name)) = ?', [mb_strtolower($clean)])
            ->first();
        if ($matched) {
            return $matched;
        }

        // Preserve isolated unit tests where contract_categories has not been seeded yet.
        if (ContractCategory::count() === 0) {
            return ContractCategory::create([
                'category_name' => $clean,
                'is_active'     => true,
            ]);
        }

        return null;
    }

    private function autoLinkVendor(int $contractId, string $bpName, ?int $userId, bool $replace = true): void
    {
        app(\App\Services\VendorSyncService::class)->syncContractVendor(
            $contractId,
            $bpName,
            $userId,
            $replace
        );
    }

    /**
     * Normalize incoming numeric contract_value while treating blank strings as null
     * and rejecting non-numeric garbage during validation.
     */
    private function normalizeContractValue(mixed $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_string($value)) {
            $trimmed = trim(str_replace([',', 'PHP', 'php', '₱', ' '], '', $value));
            return $trimmed === '' ? null : $trimmed;
        }
        return $value;
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $data = $request->all();
        $selection = $request->validate([
            'product_id' => 'nullable|integer|min:1',
            'prs_institution_id' => 'nullable|required_with:prs_branch_id|integer|min:1',
            'prs_branch_id' => 'nullable|integer|min:1',
        ]);
        if (isset($selection['prs_institution_id'])) {
            $url = trim((string) config('services.prs.institutions_url'));
            if ($url !== '') {
                try {
                    $institution = \Illuminate\Support\Facades\Http::connectTimeout(3)
                        ->acceptJson()
                        ->timeout(5)
                        ->get(rtrim($url, '/') . '/' . $selection['prs_institution_id']);

                    if ($institution->successful()) {
                        $branchIds = array_column($institution->json('data.branches', []), 'branch_id');
                        if (isset($selection['prs_branch_id']) && !in_array((int) $selection['prs_branch_id'], $branchIds, true)) {
                            throw \Illuminate\Validation\ValidationException::withMessages([
                                'prs_institution_id' => 'Select a valid PRS institution and branch.',
                            ]);
                        }
                    } elseif ($institution->notFound()) {
                        \Illuminate\Support\Facades\Log::warning('PRS institution lookup returned 404 (tunnel may have expired); continuing with local partner.', [
                            'prs_institution_id' => $selection['prs_institution_id'],
                        ]);
                    } else {
                        \Illuminate\Support\Facades\Log::warning('PRS institution lookup degraded; continuing with local partner.', [
                            'prs_institution_id' => $selection['prs_institution_id'],
                            'status'             => $institution->status(),
                        ]);
                    }
                } catch (\Illuminate\Validation\ValidationException $e) {
                    throw $e;
                } catch (\Throwable $e) {
                    \Illuminate\Support\Facades\Log::warning('PRS institution directory unreachable; continuing with local partner.', [
                        'prs_institution_id' => $selection['prs_institution_id'],
                        'error'              => $e->getMessage(),
                    ]);
                }
            }

            $partnerCode = config('services.prs.institution_partners.' . $selection['prs_institution_id']);
            if ($partnerCode !== null) {
                $partnerName = DB::table('business_partners')->where('bp_code', $partnerCode)
                    ->where('status', 'Active')->value('partner_name');
                if ($partnerName) {
                    $data['bp_name'] = $partnerName;
                }
            }
        }
        $product = null;
        if (isset($selection['product_id'])) {
            $product = \App\Models\Product::query()->where('is_active', true)->find($selection['product_id']);
            if (!$product) {
                throw \Illuminate\Validation\ValidationException::withMessages(['product_id' => 'Select an active product.']);
            }
            $data = array_replace($data, array_filter([
                'item_code'      => $product->item_code,
                'sbu_number'     => $product->sbu_number ?: \App\Models\Product::formatSbuNumber($product->sbu),
                'description'    => $product->description ?: $product->product_name,
                'equipment_name' => $product->product_name,
                'brand'          => $product->brand ?? $product->manufacturer,
                'model'          => $product->model,
                'serial_number'  => $data['serial_number'] ?? $data['serialNo'] ?? $product->serial_number,
            ], static fn ($v) => $v !== null && $v !== ''));
        }

        $rawEquipmentItems = self::normalizeEquipmentItemsPayload($data['equipment_items'] ?? $data['equipmentItems'] ?? null);
        $firstEquipment = $rawEquipmentItems[0] ?? null;

        // Normalize camelCase fields from test to snake_case
        $normalized = [
            'bp_name'         => $data['bp_name'] ?? $data['businessPartner'] ?? null,
            'category'        => $data['category'] ?? null,
            'status'          => $data['status'] ?? $data['workflow_status'] ?? null,
            'item_code'       => ($firstEquipment['item_code'] ?? null) ?: ($data['item_code'] ?? $data['itemCode'] ?? null),
            'description'     => ($firstEquipment['description'] ?? null) ?: ($data['description'] ?? null),
            'serial_number'   => ($firstEquipment['serial_number'] ?? null) ?: ($data['serial_number'] ?? $data['serialNo'] ?? null),
            'sbu_number'      => ($firstEquipment['sbu_number'] ?? null) ?: ($data['sbu_number'] ?? $data['sbuNumber'] ?? null),
            'sbsi_branch'     => $data['sbsi_branch'] ?? $data['sbsiBranch'] ?? null,
            'equipment_name'  => $firstEquipment !== null ? $firstEquipment['equipment_name'] : ($data['equipment_name'] ?? $data['equipmentName'] ?? $product?->product_name),
            'brand'           => $firstEquipment !== null ? $firstEquipment['brand'] : ($data['brand'] ?? $product?->brand ?? $product?->manufacturer),
            'model'           => $firstEquipment !== null ? $firstEquipment['model'] : ($data['model'] ?? $product?->model),
            'equipment_items' => $rawEquipmentItems,
            'region'          => $data['region'] ?? null,
            'start_date'      => $data['start_date'] ?? $data['startDate'] ?? null,
            'end_date'        => $data['end_date'] ?? $data['endDate'] ?? null,
            'document_ids'    => $data['document_ids'] ?? null,
            'draft_document_id' => $data['draft_document_id'] ?? null,
            'prs_activity_id' => $data['prs_activity_id'] ?? null,
            'contract_value'  => $this->normalizeContractValue($data['contract_value'] ?? $data['contractValue'] ?? null),
        ];

        $validator = Validator::make($normalized, [
            'bp_name'         => 'required|string|max:255',
            'category'        => 'required|string|max:255',
            'status'          => 'nullable|string|max:255',
            'item_code'       => 'required|string|max:255',
            'description'     => 'required|string',
            'serial_number'   => 'required|string|max:255',
            'sbu_number'      => 'required|string|max:255',
            'sbsi_branch'     => 'nullable|string|max:255',
            'equipment_name'  => 'nullable|string|max:255',
            'brand'           => 'nullable|string|max:255',
            'model'           => 'nullable|string|max:255',
            'equipment_items'                  => 'nullable|array|max:20',
            'equipment_items.*.product_id'     => 'nullable|integer|min:1',
            'equipment_items.*.item_code'      => 'nullable|string|max:255',
            'equipment_items.*.description'    => 'nullable|string',
            'equipment_items.*.serial_number'  => 'nullable|string|max:255',
            'equipment_items.*.sbu_number'     => 'nullable|string|max:255',
            'equipment_items.*.equipment_name' => 'nullable|string|max:255',
            'equipment_items.*.brand'          => 'nullable|string|max:255',
            'equipment_items.*.model'          => 'nullable|string|max:255',
            'equipment_items.*.from_prs'       => 'nullable|boolean',
            'equipment_items.*.locked_fields'  => 'nullable|array',
            'equipment_items.*.locked_fields.*' => 'string',
            'region'          => 'required|string|in:Luzon,Visayas,Mindanao',
            'start_date'      => 'required|date',
            'end_date'        => 'required|date|after:start_date',
            'contract_value'  => 'nullable|numeric|min:0|max:999999999999.99',
            'document_ids'    => 'nullable|array',
            'document_ids.*'  => 'string',
            'draft_document_id' => 'nullable|string|max:64',
            'prs_activity_id' => 'nullable|integer|min:1',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $incoming = $validator->validated();

        if ($this->vendorIsSuspended($incoming['bp_name'])) {
            return response()->json([
                'message' => 'This business partner/supplier is suspended and cannot be assigned to a new contract.'
            ], 422);
        }

        // Resolve IDs
        $cat = $this->resolveCategory($incoming['category']);
        if (!$cat) {
            return response()->json([
                'message' => 'The selected contract category is invalid.',
                'errors'  => ['category' => ['Select an active contract category.']],
            ], 422);
        }
        $regionId = DB::table('contract_regions')
            ->where('region_name', $incoming['region'])
            ->value('region_id');

        if (!$regionId) {
            return response()->json(['message' => 'Invalid region.'], 422);
        }

        $userId = $request->get('auth_id');
        $role = $request->get('auth_role');
        $linkable = \App\Models\Document::whereIn('_id', $incoming['document_ids'] ?? [])
            ->whereNull('contract_id')->where('uploaded_by', (int) $userId)->get();
        $requestedDraft = $incoming['draft_document_id'] ?? null;
        $draft = $linkable->first(fn ($document) => $document->file_type === 'pdf' && $document->file_path
            && ($requestedDraft === null || (string) $document->getKey() === $requestedDraft));
        if (!$draft) {
            throw \Illuminate\Validation\ValidationException::withMessages(['document_ids' => 'Upload a draft PDF before submitting the contract.']);
        }

        $activeWorkflow = $this->approvalEngine->isEnabled()
            ? $this->approvalEngine->resolveActiveWorkflow((int) $cat->category_id)
            : null;
        $approvalStatus = ContractApprovalStatus::firstOrCreate(['status_name' => 'Pending']);

        $contract = Contract::create([
            'category_id'        => $cat->category_id,
            'approval_status_id' => $approvalStatus->approval_status_id,
            'workflow_status_id' => null,
            'execution_required' => true,
            'execution_draft_id' => (string) $draft->getKey(),
            'bp_name'            => $incoming['bp_name'],
            'item_code'          => $incoming['item_code'],
            'description'        => $incoming['description'],
            'serial_number'      => $incoming['serial_number'],
            'sbu_number'         => $incoming['sbu_number'],
            'sbsi_branch'        => $incoming['sbsi_branch'] ?? null,
            'equipment_name'     => $incoming['equipment_name'] ?? null,
            'brand'              => $incoming['brand'] ?? null,
            'model'              => $incoming['model'] ?? null,
            'equipment_items'    => !empty($incoming['equipment_items'])
                ? $incoming['equipment_items']
                : (($incoming['equipment_name'] || $incoming['brand'] || $incoming['model'])
                    ? [[
                        'equipment_name' => $incoming['equipment_name'] ?? null,
                        'brand'          => $incoming['brand'] ?? null,
                        'model'          => $incoming['model'] ?? null,
                    ]]
                    : null),
            'region_id'          => $regionId,
            'start_date'         => $incoming['start_date'],
            'end_date'           => $incoming['end_date'],
            'contract_value'     => $incoming['contract_value'] ?? null,
            'created_by'         => $userId,
            'prs_activity_id'    => $incoming['prs_activity_id'] ?? null,
            'product_id'         => $product?->id,
            'product_snapshot'   => $product?->catalogDetails(),
            'prs_institution_id' => $selection['prs_institution_id'] ?? null,
            'prs_branch_id'      => $selection['prs_branch_id'] ?? null,
        ]);

        // Link MongoDB documents (only unlinked / orphan documents to prevent document hijacking)
        if (!empty($incoming['document_ids'])) {
            $linkableIds = $linkable
                ->map(fn ($doc) => (string) $doc->getKey())
                ->all();

            if (!empty($linkableIds)) {
                \App\Models\Document::whereIn('_id', $linkableIds)
                    ->whereNull('contract_id')->where('uploaded_by', (int) $userId)
                    ->update(['contract_id' => $contract->contract_id]);
                $draft->refresh();
                if ((int) $draft->contract_id !== (int) $contract->getKey()) {
                    Contract::whereKey($contract->getKey())->delete();
                    abort(409, 'The draft PDF has already been used.');
                }
                $draft->update(['doc_category' => 'draft']);

                // Audit log each linked document
                foreach ($linkableIds as $docId) {
                    $this->auditLogService->log(
                        'document_linked',
                        'Document',
                        $docId,
                        $userId,
                        [],
                        ['contract_id' => $contract->contract_id],
                        $request->get('auth_department')
                    );
                }
            }
        }

        // Auto-link to business partner/supplier if exists
        $this->autoLinkVendor((int) $contract->contract_id, $contract->bp_name, (int) $userId);

        // Audit Logging
        $this->auditLogService->log(
            'created',
            'Contract',
            $contract->contract_id,
            $userId,
            [],
            $contract->toArray(),
            $request->get('auth_department')
        );

        $contract->load(['documents', 'category', 'approvalStatus', 'workflowStatus', 'region']);

        // Contracts without an active workflow use standard manager approval.
        if ($activeWorkflow) {
            $this->approvalEngine->startInstance($contract, $activeWorkflow);
            $contract->refresh()->load(['documents', 'category', 'approvalStatus', 'workflowStatus', 'region']);
        }

        SyncContractToMeilisearch::dispatch((int) $contract->getKey());

        // Notify Manager if an Employee in Sales & Marketing department creates a contract
        if ($role === 'Employee' && $request->get('auth_department') === 'Sales & Marketing') {
            $authUser = $request->get('auth_user');
            $userName = trim(($authUser['first_name'] ?? '') . ' ' . ($authUser['last_name'] ?? ''));
            if (empty($userName)) {
                $userName = $authUser['username'] ?? 'A Sales & Marketing Employee';
            }
            $contractLabel = \App\Services\NotificationService::contractLabel($contract);
            $notifMessage = "{$userName} sent {$contractLabel} and is requesting a review.";

            try {
                app(\App\Services\NotificationService::class)->push(
                    (int) $contract->contract_id,
                    'sales_marketing_review',
                    $notifMessage,
                    'Manager'
                );
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error("Failed to push sales & marketing review notification: " . $e->getMessage());
            }
        }

        $this->notifyPrsOfContractLink($contract);
        app(RealtimeEventPublisher::class)->publish('contracts', 'created', $contract->contract_id, $contract->contract_id, $userId ? (int) $userId : null);

        return response()->json([
            'message' => 'Contract created successfully.',
            'data'    => $this->formatContract($contract)
        ], 201);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, $id)
    {
        $contract = Contract::where('contract_code', $id)
            ->orWhere('contract_id', is_numeric($id) ? (int) $id : 0)
            ->first();

        if (!$contract) {
            return response()->json(['message' => 'Contract not found.'], 404);
        }

        if ($contract->isExpiredReadOnly()) {
            return response()->json([
                'message' => Contract::EXPIRED_READONLY_MESSAGE,
            ], 422);
        }

        if (!empty($contract->signed_document_id)) {
            return response()->json([
                'message' => 'Signed contracts are legally binding and cannot be edited directly. Submit a formal contract amendment instead.',
            ], 409);
        }

        // Authorization check if Sales / Employee editing another user's contract (allow unassigned Drafts)
        $role = $request->get('auth_role');
        $userId = $request->get('auth_id');
        if ($forbidden = $this->externalDraftForbiddenResponse($contract, $role)) {
            return $forbidden;
        }
        if (in_array($role, ['Sales', 'Employee']) && !$this->salesCanAccessContract($contract, $userId)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $data = $request->all();

        // Normalize
        $hasEquipmentItemsKey = array_key_exists('equipment_items', $data) || array_key_exists('equipmentItems', $data);
        $rawUpdateEquipmentItems = $hasEquipmentItemsKey
            ? self::normalizeEquipmentItemsPayload($data['equipment_items'] ?? $data['equipmentItems'] ?? null)
            : null;
        $firstUpdateEquipment = $rawUpdateEquipmentItems[0] ?? null;

        $normalized = [
            'bp_name'         => $data['bp_name'] ?? $data['businessPartner'] ?? null,
            'category'        => $data['category'] ?? null,
            'status'          => $data['status'] ?? $data['workflow_status'] ?? null,
            'item_code'       => ($firstUpdateEquipment['item_code'] ?? null) ?: ($data['item_code'] ?? $data['itemCode'] ?? null),
            'description'     => ($firstUpdateEquipment['description'] ?? null) ?: ($data['description'] ?? null),
            'serial_number'   => ($firstUpdateEquipment['serial_number'] ?? null) ?: ($data['serial_number'] ?? $data['serialNo'] ?? null),
            'sbu_number'      => ($firstUpdateEquipment['sbu_number'] ?? null) ?: ($data['sbu_number'] ?? $data['sbuNumber'] ?? null),
            'sbsi_branch'     => $data['sbsi_branch'] ?? $data['sbsiBranch'] ?? $contract->sbsi_branch,
            'equipment_name'  => $hasEquipmentItemsKey
                ? ($firstUpdateEquipment['equipment_name'] ?? null)
                : (array_key_exists('equipment_name', $data) || array_key_exists('equipmentName', $data)
                    ? ($data['equipment_name'] ?? $data['equipmentName'] ?? null)
                    : $contract->equipment_name),
            'brand'           => $hasEquipmentItemsKey
                ? ($firstUpdateEquipment['brand'] ?? null)
                : (array_key_exists('brand', $data) ? $data['brand'] : $contract->brand),
            'model'           => $hasEquipmentItemsKey
                ? ($firstUpdateEquipment['model'] ?? null)
                : (array_key_exists('model', $data) ? $data['model'] : $contract->model),
            'equipment_items' => $hasEquipmentItemsKey ? $rawUpdateEquipmentItems : $contract->equipment_items,
            'region'          => $data['region'] ?? null,
            'start_date'      => $data['start_date'] ?? $data['startDate'] ?? null,
            'end_date'        => $data['end_date'] ?? $data['endDate'] ?? null,
            'document_ids'    => $data['document_ids'] ?? null,
        ];
        $hasContractValueKey = array_key_exists('contract_value', $data) || array_key_exists('contractValue', $data);
        if ($hasContractValueKey) {
            $normalized['contract_value'] = $this->normalizeContractValue($data['contract_value'] ?? $data['contractValue'] ?? null);
        }

        $validator = Validator::make($normalized, [
            'bp_name'         => 'required|string|max:255',
            'category'        => 'required|string|max:255',
            'status'          => 'nullable|string|max:255',
            'item_code'       => 'required|string|max:255',
            'description'     => 'required|string',
            'serial_number'   => 'required|string|max:255',
            'sbu_number'      => 'required|string|max:255',
            'sbsi_branch'     => 'nullable|string|max:255',
            'equipment_name'  => 'nullable|string|max:255',
            'brand'           => 'nullable|string|max:255',
            'model'           => 'nullable|string|max:255',
            'equipment_items'                  => 'nullable|array|max:20',
            'equipment_items.*.product_id'     => 'nullable|integer|min:1',
            'equipment_items.*.item_code'      => 'nullable|string|max:255',
            'equipment_items.*.description'    => 'nullable|string',
            'equipment_items.*.serial_number'  => 'nullable|string|max:255',
            'equipment_items.*.sbu_number'     => 'nullable|string|max:255',
            'equipment_items.*.equipment_name' => 'nullable|string|max:255',
            'equipment_items.*.brand'          => 'nullable|string|max:255',
            'equipment_items.*.model'          => 'nullable|string|max:255',
            'equipment_items.*.from_prs'       => 'nullable|boolean',
            'equipment_items.*.locked_fields'  => 'nullable|array',
            'equipment_items.*.locked_fields.*' => 'string',
            'region'          => 'required|string|in:Luzon,Visayas,Mindanao',
            'start_date'      => 'required|date',
            'end_date'        => 'required|date|after:start_date',
            'contract_value'  => 'nullable|numeric|min:0|max:999999999999.99',
            'document_ids'    => 'nullable|array',
            'document_ids.*'  => 'string',
        ]);

        if ($validator->fails()) {
            return response()->json(['errors' => $validator->errors()], 422);
        }

        $incoming = $validator->validated();

        if ($contract->approvalStatus?->status_name === 'Draft') {
            $hasDraftPdf = array_key_exists('document_ids', $data)
                ? \App\Models\Document::whereIn('_id', $incoming['document_ids'] ?? [])
                    ->where(fn ($q) => $q->whereNull('contract_id')->orWhere('contract_id', $contract->contract_id))
                    ->where('file_type', 'pdf')
                    ->get()
                    ->contains(fn ($d) => !empty($d->file_path))
                : \App\Models\Document::where('contract_id', $contract->contract_id)
                    ->where('file_type', 'pdf')
                    ->get()
                    ->contains(fn ($d) => !empty($d->file_path));

            if (!$hasDraftPdf) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'document_ids' => 'Upload or generate a contract PDF before saving or submitting a draft.',
                ]);
            }
        }

        if ($incoming['bp_name'] !== $contract->bp_name && $this->vendorIsSuspended($incoming['bp_name'])) {
            return response()->json([
                'message' => 'This business partner/supplier is suspended and cannot be assigned to a new contract.'
            ], 422);
        }

        $cat = $this->resolveCategory($incoming['category']);
        if (!$cat) {
            // Allow keeping the contract's own existing category even if that
            // contract type was archived/deactivated after the contract was created.
            $currentCat = $contract->category;
            if (
                $currentCat
                && mb_strtolower(trim((string) $currentCat->category_name)) === mb_strtolower(trim($incoming['category']))
            ) {
                $cat = $currentCat;
            }
        }
        if (!$cat) {
            return response()->json([
                'message' => 'The selected contract category is invalid.',
                'errors'  => ['category' => ['Select an active contract category.']],
            ], 422);
        }
        $regionId = DB::table('contract_regions')
            ->where('region_name', $incoming['region'])
            ->value('region_id');

        if (!$regionId) {
            return response()->json(['message' => 'Invalid region.'], 422);
        }

        $oldData = $contract->toArray();

        $updatePayload = [
            'category_id'   => $cat->category_id,
            'bp_name'       => $incoming['bp_name'],
            'item_code'     => $incoming['item_code'],
            'description'   => $incoming['description'],
            'serial_number'  => $incoming['serial_number'],
            'sbu_number'     => $incoming['sbu_number'],
            'sbsi_branch'    => $incoming['sbsi_branch'] ?? $contract->sbsi_branch,
            'equipment_name' => $incoming['equipment_name'] ?? null,
            'brand'          => $incoming['brand'] ?? null,
            'model'          => $incoming['model'] ?? null,
            'equipment_items' => !empty($incoming['equipment_items'])
                ? $incoming['equipment_items']
                : (($incoming['equipment_name'] || $incoming['brand'] || $incoming['model'])
                    ? [[
                        'equipment_name' => $incoming['equipment_name'] ?? null,
                        'brand'          => $incoming['brand'] ?? null,
                        'model'          => $incoming['model'] ?? null,
                    ]]
                    : null),
            'region_id'      => $regionId,
            'start_date'    => $incoming['start_date'],
            'end_date'      => $incoming['end_date'],
        ];
        if ($hasContractValueKey) {
            $updatePayload['contract_value'] = $incoming['contract_value'] ?? null;
        }

        if (!$contract->execution_required && !empty($incoming['status'])) {
            $stat = ContractStatus::firstOrCreate(['status_name' => $incoming['status']]);
            $updatePayload['workflow_status_id'] = $stat->status_id;
        }

        // Reset approval status to pending if the contract was rejected and is being edited by the employee/sales owner
        $wasRejected = $contract->approvalStatus?->status_name === 'Rejected';
        if (in_array($role, ['Sales', 'Employee']) && $wasRejected) {
            $pendingStatus = ContractApprovalStatus::firstOrCreate(['status_name' => 'Pending']);
            $updatePayload['approval_status_id'] = $pendingStatus->approval_status_id;
        }

        $contract->update($updatePayload);

        // Dynamic Approval Workflow Engine (Phase 5): if this contract has
        // a prior rejected run through the engine, resubmitting creates a
        // new ApprovalInstance per the workflow's resubmit_mode (restart
        // at step 1, or resume at the step that rejected). No-op for
        // contracts never routed through the engine, or whose latest run
        // isn't in revisions_required.
        if ($wasRejected && $this->approvalEngine->isEnabled()) {
            $this->approvalEngine->resubmit($contract->refresh());
        }

        // Link MongoDB documents and delete removed ones
        $incomingDocIds = $incoming['document_ids'] ?? [];
        
        $currentDocs = \App\Models\Document::where('contract_id', $contract->contract_id)->get();
        foreach ($currentDocs as $doc) {
            $docIdStr = (string)$doc->getKey();
            if ($contract->execution_required && ($doc->doc_category || $docIdStr === $contract->execution_draft_id)) {
                continue;
            }
            if (!in_array($docIdStr, $incomingDocIds)) {
                if ($doc->file_path) {
                    $disk = config('filesystems.default', 'local');
                    \Illuminate\Support\Facades\Storage::disk($disk)->delete($doc->file_path);
                }
                
                $oldDocData = $doc->toArray();
                $doc->delete();
                
                $this->auditLogService->log(
                    'document_deleted',
                    'Document',
                    $docIdStr,
                    $userId,
                    $oldDocData,
                    []
                );
            }
        }

        if (!empty($incomingDocIds)) {
            $linkableIds = \App\Models\Document::whereIn('_id', $incomingDocIds)
                ->where(function ($q) use ($contract) {
                    $q->whereNull('contract_id')
                      ->orWhere('contract_id', $contract->contract_id);
                })
                ->get()
                ->map(fn ($doc) => (string) $doc->getKey())
                ->all();

            if (!empty($linkableIds)) {
                \App\Models\Document::whereIn('_id', $linkableIds)
                    ->update(['contract_id' => $contract->contract_id]);

                if (empty($contract->execution_draft_id)) {
                    $firstPdf = \App\Models\Document::whereIn('_id', $linkableIds)
                        ->where('file_type', 'pdf')
                        ->get()
                        ->sortByDesc(fn ($d) => (string) $d->getKey())
                        ->first();
                    if ($firstPdf) {
                        $firstPdfId = (string) $firstPdf->getKey();
                        $contract->update(['execution_draft_id' => $firstPdfId]);
                        if (empty($firstPdf->doc_category)) {
                            $firstPdf->update(['doc_category' => 'draft']);
                        }
                    }
                }

                // Audit log only newly linked documents (not ones that were already linked)
                $previouslyLinkedIds = $currentDocs->map(fn ($d) => (string) $d->getKey())->toArray();
                foreach ($linkableIds as $docId) {
                    if (!in_array($docId, $previouslyLinkedIds)) {
                        $this->auditLogService->log(
                            'document_linked',
                            'Document',
                            $docId,
                            $userId,
                            [],
                            ['contract_id' => $contract->contract_id],
                            $request->get('auth_department')
                        );
                    }
                }
            }
        }

        // Clear old associations and re-link
        $this->autoLinkVendor((int) $contract->contract_id, $contract->bp_name, (int) $userId, true);

        // Audit Logging
        $this->auditLogService->log(
            'updated',
            'Contract',
            $contract->contract_id,
            $userId,
            $oldData,
            $contract->toArray(),
            $request->get('auth_department')
        );

        $contract->load(['documents', 'category', 'approvalStatus', 'workflowStatus', 'region']);

        $this->notifyExternalSubsystems($contract, 'contract.updated');

        SyncContractToMeilisearch::dispatch((int) $contract->getKey());
        app(RealtimeEventPublisher::class)->publish('contracts', 'updated', $contract->contract_id, $contract->contract_id, $userId ? (int) $userId : null);

        return response()->json([
            'message' => 'Contract updated successfully.',
            'data'    => $this->formatContract($contract),
        ]);
    }

    /**
     * Attach or replace the draft PDF on an editable Draft contract (e.g. from Contract Generator).
     */
    public function attachDraftDocument(Request $request, $id)
    {
        $contract = Contract::with(['category', 'approvalStatus', 'workflowStatus', 'region', 'documents'])
            ->where('contract_code', $id)
            ->orWhere('contract_id', is_numeric($id) ? (int) $id : 0)
            ->firstOrFail();

        $role = $request->get('auth_role');
        $userId = $request->get('auth_id');
        if ($forbidden = $this->externalDraftForbiddenResponse($contract, $role)) {
            return $forbidden;
        }
        if (in_array($role, ['Sales', 'Employee'], true) && !$this->salesCanAccessContract($contract, $userId)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        if ($contract->approvalStatus?->status_name !== 'Draft') {
            return response()->json(['message' => 'Only Draft contracts can attach draft documents here.'], 409);
        }

        $validated = $request->validate([
            'document_id' => 'required|string|max:64',
        ]);

        $doc = \App\Models\Document::where('_id', $validated['document_id'])
            ->where(function ($q) use ($contract, $userId, $role) {
                $q->where('contract_id', $contract->contract_id)
                    ->orWhere(function ($uq) use ($userId, $role) {
                        $uq->whereNull('contract_id');
                        if ($role !== 'Admin' && $role !== 'Super Admin') {
                            $uq->where('uploaded_by', (int) $userId);
                        }
                    });
            })
            ->first();

        if (!$doc || $doc->file_type !== 'pdf' || empty($doc->file_path)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'document_id' => 'Attach a valid uploaded PDF document.',
            ]);
        }

        $docIdStr = (string) $doc->getKey();
        $doc->update([
            'contract_id'  => $contract->contract_id,
            'doc_category' => 'draft',
        ]);
        $contract->update([
            'execution_required' => true,
            'execution_draft_id' => $docIdStr,
        ]);

        $this->auditLogService->log(
            'document_linked',
            'Document',
            $docIdStr,
            $userId,
            [],
            ['contract_id' => $contract->contract_id, 'doc_category' => 'draft'],
            $request->get('auth_department')
        );

        $contract = Contract::with(['documents', 'category', 'approvalStatus', 'workflowStatus', 'region'])
            ->withExists('pendingApprovalInstances as has_pending_approval_workflow')
            ->findOrFail($contract->contract_id);

        app(RealtimeEventPublisher::class)->publish('documents', 'draft_attached', $docIdStr, $contract->contract_id, $userId ? (int) $userId : null);

        return response()->json([
            'message' => 'Draft PDF attached.',
            'data'    => $this->formatContract($contract),
        ]);
    }

    /**
     * Transition an editable Draft contract (e.g., from PRS 2.3 closing handoff or SERMS 1.3) into Pending approval.
     */
    public function submitDraft(Request $request, $id)
    {
        $contract = Contract::with(['category', 'approvalStatus', 'workflowStatus', 'region', 'documents'])
            ->where('contract_code', $id)
            ->orWhere('contract_id', is_numeric($id) ? (int) $id : 0)
            ->firstOrFail();

        $role = $request->get('auth_role');
        $userId = $request->get('auth_id');
        if ($forbidden = $this->externalDraftForbiddenResponse($contract, $role)) {
            return $forbidden;
        }
        if (in_array($role, ['Sales', 'Employee'], true) && !$this->salesCanAccessContract($contract, $userId)) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        if ($contract->approvalStatus?->status_name !== 'Draft') {
            return response()->json(['message' => 'Only Draft contracts can be submitted for approval.'], 409);
        }

        $draftPdf = \App\Models\Document::where('contract_id', (int) $contract->getKey())
            ->where('file_type', 'pdf')
            ->get()
            ->sortByDesc(fn ($d) => (string) $d->getKey())
            ->first(fn ($d) => !empty($d->file_path));

        if (!$draftPdf) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'document_ids' => 'Upload or generate a contract PDF before submitting the draft.',
            ]);
        }

        $oldData = $contract->toArray();
        $pendingStatus = ContractApprovalStatus::firstOrCreate(['status_name' => 'Pending']);
        $updates = [
            'approval_status_id' => $pendingStatus->approval_status_id,
            'execution_required' => true,
        ];

        if (empty($contract->execution_draft_id)) {
            $updates['execution_draft_id'] = (string) $draftPdf->getKey();
            if (empty($draftPdf->doc_category)) {
                $draftPdf->update(['doc_category' => 'draft']);
            }
        }

        if ($contract->created_by === null && in_array($role, ['Sales', 'Employee'], true) && $userId) {
            $updates['created_by'] = (int) $userId;
        }

        $contract->update($updates);

        if ($this->approvalEngine->isEnabled() && $contract->category_id) {
            $activeWorkflow = $this->approvalEngine->resolveActiveWorkflow((int) $contract->category_id);
            if ($activeWorkflow) {
                $this->approvalEngine->startInstance($contract->refresh(), $activeWorkflow);
            }
        }

        $this->auditLogService->log(
            'draft_submitted',
            'Contract',
            $contract->contract_id,
            $userId,
            $oldData,
            $contract->fresh()->toArray(),
            $request->get('auth_department')
        );

        try {
            $contractLabel = \App\Services\NotificationService::contractLabel($contract);
            app(\App\Services\NotificationService::class)->push(
                (int) $contract->contract_id,
                'manager_approval_request',
                "Draft contract {$contractLabel} has been submitted for approval.",
                'Manager,Admin'
            );
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error('Failed to push submit-draft notification: ' . $e->getMessage());
        }

        $contract = Contract::with(['documents', 'category', 'approvalStatus', 'workflowStatus', 'region'])
            ->withExists('pendingApprovalInstances as has_pending_approval_workflow')
            ->findOrFail($contract->contract_id);

        $this->notifyPrsOfContractLink($contract);
        try {
            SyncContractToMeilisearch::dispatch((int) $contract->getKey());
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Meilisearch sync skipped after submit-draft: ' . $e->getMessage());
        }

        app(RealtimeEventPublisher::class)->publish('contracts', 'submitted', $contract->contract_id, $contract->contract_id, $userId ? (int) $userId : null);

        return response()->json([
            'message' => 'Draft contract submitted for approval.',
            'data'    => $this->formatContract($contract),
        ]);
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(Request $request, $id)
    {
        $contract = Contract::where('contract_code', $id)
            ->orWhere('contract_id', is_numeric($id) ? (int) $id : 0)
            ->first();

        if (!$contract) {
            return response()->json(['message' => 'Contract not found.'], 404);
        }

        if ($contract->isExpiredReadOnly()) {
            return response()->json([
                'message' => Contract::EXPIRED_READONLY_MESSAGE,
            ], 422);
        }

        if (!empty($contract->signed_document_id)) {
            return response()->json([
                'message' => 'Signed contracts are legally binding and cannot be deleted.',
            ], 409);
        }

        $userId = $request->get('auth_id');

        // Row-level authorization: Sales/Employee may only delete contracts
        // they created (mirrors show() / update()). Managers and Admins are
        // unaffected; the route's permission middleware still applies.
        $role = $request->get('auth_role');
        if (in_array($role, ['Sales', 'Employee'], true) && (int) $contract->created_by !== (int) $userId) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        // Delete all associated documents
        $associatedDocs = \App\Models\Document::where('contract_id', $contract->contract_id)->get();
        foreach ($associatedDocs as $doc) {
            if ($doc->file_path) {
                $disk = config('filesystems.default', 'local');
                \Illuminate\Support\Facades\Storage::disk($disk)->delete($doc->file_path);
            }
            
            $oldDocData = $doc->toArray();
            $doc->delete();
            
            $this->auditLogService->log(
                'document_deleted',
                'Document',
                (string)$doc->getKey(),
                $userId,
                $oldDocData,
                []
            );
        }

        $oldData = $contract->toArray();
        $contractId = $contract->contract_id;
        app(\App\Services\VendorSyncService::class)->detachDeletedContract((int) $contractId);
        $contract->delete();

        // Audit Logging
        $this->auditLogService->log(
            'deleted',
            'Contract',
            $contractId,
            $userId,
            $oldData,
            [],
            $request->get('auth_department')
        );

        RemoveContractFromMeilisearch::dispatch((int) $contractId);
        app(RealtimeEventPublisher::class)->publish('contracts', 'deleted', $contractId, $contractId, $userId ? (int) $userId : null);

        return response()->json(['message' => 'Contract deleted successfully.']);
    }

    public function dashboardSummary(Request $request)
    {
        $query = Contract::with([
            'category' => fn ($q) => $q->withExists('activeWorkflow as has_active_workflow'),
            'approvalStatus',
            'workflowStatus',
            'region',
        ])->withExists('pendingApprovalInstances as has_pending_approval_workflow');

        $role = $request->get('auth_role');
        if (in_array($role, ['Sales', 'Employee'])) {
            $this->applySalesScope($query, $request);
        }

        $this->applyDefaultContractOrdering($query);
        $contracts = $query->get();

        $userIds = $contracts->pluck('created_by')->filter()->unique()->toArray();
        $users = $this->authService->getUsersBatch($userIds);
        $userMap = collect($users)->keyBy('id');

        return response()->json([
            'data' => $contracts->map(function ($c) use ($userMap) {
                $creatorName = null;
                if ($c->created_by && $userMap->has($c->created_by)) {
                    $u = $userMap->get($c->created_by);
                    $creatorName = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
                } elseif ($c->source_system === 'PRS') {
                    $creatorName = 'PRS Employee';
                }

                return [
                    'contract_id'     => $c->contract_code ?? (string) $c->contract_id,
                    'contract_db_id'  => $c->contract_id,
                    'contract_code'   => $c->contract_code,
                    'bp_name'         => $c->bp_name,
                    'category'        => $c->category?->category_name,
                    'has_category_workflow' => (bool) ($c->category?->getAttribute('has_active_workflow') ?? false),
                    'approval_status' => $c->approvalStatus?->status_name,
                    'has_pending_approval_workflow' => (bool) ($c->has_pending_approval_workflow ?? false),
                    'workflow_status' => $c->workflowStatus?->status_name,
                    'item_code'       => $c->item_code,
                    'description'     => $c->description,
                    'serial_number'   => $c->serial_number,
                    'sbu_number'      => $c->sbu_number,
                    'region'          => $c->region?->region_name,
                    'start_date'       => $c->start_date?->toDateString(),
                    'end_date'         => $c->end_date?->toDateString(),
                    'lifecycle_status' => $c->lifecycle_status,
                    'execution_required' => $c->execution_required,
                    'created_by'       => $c->created_by,
                    'creator_name'     => $creatorName,
                    'prs_activity_id'  => $c->prs_activity_id,
                    'source_system'    => $c->source_system,
                    'source_reference_id' => $c->source_reference_id,
                    'supporting_expense_summary' => $c->supporting_expense_summary,
                    'created_at'       => $c->created_at?->toISOString(),
                    'documents'        => [],
                ];
            })->values(),
        ]);
    }

    public function indexRequests(Request $request)
    {
        $query = Contract::with([
            'documents',
            'category' => fn ($q) => $q->withExists('activeWorkflow as has_active_workflow'),
            'approvalStatus',
            'workflowStatus',
            'region',
        ])->withExists('pendingApprovalInstances as has_pending_approval_workflow');

        $role = $request->get('auth_role');
        if (in_array($role, ['Sales', 'Employee'], true) || (
            !in_array($role, ['Admin', 'Super Admin'], true)
            && !in_array('cms.contracts.approve', $request->get('auth_permissions', []), true)
        )) {
            $this->applySalesScope($query, $request);
        } elseif ($request->filled('created_by')) {
            $query->where('created_by', $request->created_by);
        }

        $excludedStatusIds = ContractApprovalStatus::whereIn('status_name', ['Draft', 'Approved'])
            ->pluck('approval_status_id')
            ->all();
        if (!empty($excludedStatusIds)) {
            $query->where(function ($q) use ($excludedStatusIds) {
                $q->whereNull('approval_status_id')
                    ->orWhereNotIn('approval_status_id', $excludedStatusIds);
            });
        }

        if ($request->filled('approval_status')) {
            $approvalStatusId = DB::table('contract_approval_statuses')
                ->where('status_name', $request->approval_status)
                ->value('approval_status_id');

            if ($approvalStatusId) {
                $query->where('approval_status_id', $approvalStatusId);
            }
        }

        $sortDir = strtolower((string) $request->query('sort_dir', 'desc')) === 'asc' ? 'asc' : 'desc';
        $this->applyDefaultContractOrdering($query, $sortDir);

        $contracts = $query->get();

        $userIds = $contracts->pluck('created_by')->filter()->unique()->toArray();
        $users = $this->authService->getUsersBatch($userIds);
        $userMap = collect($users)->keyBy('id');

        $contracts->each(function ($c) use ($userMap) {
            if ($c->created_by && $userMap->has($c->created_by)) {
                $u = $userMap->get($c->created_by);
                $c->creator_name = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
            }
        });

        return response()->json([
            'data' => $contracts->map(fn ($c) => $this->formatContract($c))->values(),
        ]);
    }

    public function show(Request $request, $id)
    {
        $contract = Contract::with([
            'documents',
            'category' => fn ($q) => $q->withExists('activeWorkflow as has_active_workflow'),
            'approvalStatus',
            'workflowStatus',
            'region',
        ])->withExists('pendingApprovalInstances as has_pending_approval_workflow')->where('contract_code', $id)
          ->orWhere('contract_id', is_numeric($id) ? (int) $id : 0)
          ->firstOrFail();

        $role = $request->get('auth_role');
        if (in_array($role, ['Sales', 'Employee']) && !$this->salesCanAccessContract($contract, $request->get('auth_id'))) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        if ($contract->prs_activity_id) {
            $contract->setAttribute('prs_closing_outcome', DB::table('prs_closing_events')
                ->where('prs_activity_id', $contract->prs_activity_id)
                ->orderByDesc('revision')
                ->value('outcome'));
        }

        if ($contract->created_by) {
            $users = $this->authService->getUsersBatch([$contract->created_by]);
            if (!empty($users)) {
                $u = $users[0];
                $contract->creator_name = trim(($u['first_name'] ?? '') . ' ' . ($u['last_name'] ?? ''));
            }
        }

        return response()->json([
            'data' => $this->formatContract($contract),
        ]);
    }

    public function updateStatus(Request $request, $id)
    {
        $contract = Contract::where('contract_code', $id)
            ->orWhere('contract_id', is_numeric($id) ? (int) $id : 0)
            ->firstOrFail();

        if ($contract->isExpiredReadOnly()) {
            return response()->json([
                'message' => Contract::EXPIRED_READONLY_MESSAGE,
            ], 422);
        }

        $role = $request->get('auth_role');
        if (in_array($role, ['Sales', 'Employee']) && $contract->created_by !== null && (int) $contract->created_by !== (int) $request->get('auth_id')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        // Separation of Duties: a contract creator cannot approve or reject
        // their own contract when enforce_sod is active.
        if (
            config('services.features.enforce_sod')
            && $contract->created_by !== null
            && (int) $contract->created_by === (int) $request->get('auth_id')
        ) {
            return response()->json([
                'message' => 'You cannot approve or reject a contract you created.',
            ], 403);
        }

        // Dynamic Approval Workflow Engine (Phase 5): this legacy endpoint
        // is for the single-manager-approval flow only. A contract with an
        // in-progress (or awaiting-resubmission) engine instance must be
        // actioned via POST /contracts/{id}/approval-tasks/{taskId}/decision
        // instead — throws a 409 pointing there.
        $this->approvalEngine->guardLegacyStatusUpdate((int) $contract->contract_id);

        $request->validate([
            'approval_status' => 'required|string|in:Approved,Rejected',
            'workflow_status' => 'nullable|string',
            'rejection_reason' => 'nullable|string',
        ]);

        // US-023: Mandatory approval gate for High/Critical-risk contracts —
        // DISABLED BY DEFAULT (config('services.features.high_risk_approval_gate_enabled')).
        // AI Risk Assessment is currently advisory only: it surfaces a
        // flag/warning on the contract but never blocks approval. This gate
        // is kept in the codebase, inert, so it can be re-enabled later
        // (set HIGH_RISK_APPROVAL_GATE_ENABLED=true) without further code changes.
        if ($request->approval_status === 'Approved' && config('services.features.high_risk_approval_gate_enabled')) {
            $gateResult = app(\App\Services\HighRiskApprovalGateService::class)
                ->checkGate((int) $contract->contract_id);

            if ($gateResult['blocked']) {
                return response()->json([
                    'message' => 'This contract is High/Critical risk and requires a recorded high-risk approval (with rationale) before it can be marked Approved.',
                    'risk_level' => $gateResult['risk_level'],
                    'requires_high_risk_approval' => true,
                ], 422);
            }
        }

        $approvalStatusId = DB::table('contract_approval_statuses')
            ->where('status_name', $request->approval_status)
            ->value('approval_status_id');

        if (!$approvalStatusId) {
            return response()->json(['message' => 'Invalid approval status.'], 422);
        }

        $workflowStatusId = null;
        $usesExecution = $contract->execution_required || !$request->filled('workflow_status');
        if ($usesExecution) {
            abort_unless(in_array($role, ['Manager', 'Admin', 'Super Admin'], true), 403);
            $workflowStatusId = $request->approval_status === 'Approved'
                ? ContractStatus::where('status_name', 'SBSI Review')->value('status_id') : null;
        } elseif ($request->filled('workflow_status')) {
            $workflowStatusId = DB::table('contract_statuses')
                ->where('status_name', $request->workflow_status)
                ->value('status_id');

            if (!$workflowStatusId) {
                return response()->json(['message' => 'Invalid workflow status.'], 422);
            }
        }

        $updateData = [
            'approval_status_id' => $approvalStatusId,
            'workflow_status_id' => $workflowStatusId,
        ];
        if ($usesExecution) {
            $updateData['execution_required'] = true;
            $updateData['rejection_reason'] = null;
            $updateData['internal_approved_at'] = $request->approval_status === 'Approved' ? now() : null;
        }

        if ($request->approval_status === 'Rejected') {
            $updateData['notify_manager_count'] = 0;
            $updateData['rejection_reason'] = $request->rejection_reason;
        }

        if ($contract->execution_required) {
            $pendingId = ContractApprovalStatus::where('status_name', 'Pending')->value('approval_status_id');
            $updated = Contract::whereKey($contract->getKey())->where('approval_status_id', $pendingId)->update($updateData);
            abort_unless($updated === 1, 409, 'The contract is no longer awaiting internal approval.');
            $contract->refresh();
        } else {
            $contract->update($updateData);
        }

        if (in_array($request->approval_status, ['Approved', 'Rejected']) && $contract->created_by) {
            $contractLabel = \App\Services\NotificationService::contractLabel($contract);
            $message = "Your contract request {$contractLabel} has been {$request->approval_status}.";
            try {
                app(\App\Services\NotificationService::class)->push(
                    (int) $contract->contract_id,
                    'contract_status_updated',
                    $message,
                    'Employee,Sales',
                    (int) $contract->created_by
                );
            } catch (\Exception $e) {
                \Illuminate\Support\Facades\Log::error("Failed to push contract status notification: " . $e->getMessage());
            }
        }

        $contract->load(['documents', 'category', 'approvalStatus', 'workflowStatus', 'region']);

        $this->notifyExternalSubsystems($contract, 'contract.approved');

        SyncContractToMeilisearch::dispatch((int) $contract->getKey());
        app(RealtimeEventPublisher::class)->publish('contracts', 'status_updated', $contract->contract_id, $contract->contract_id, $request->get('auth_id') ? (int) $request->get('auth_id') : null);

        return response()->json([
            'message' => 'Contract status updated.',
            'data'    => $this->formatContract($contract),
        ]);
    }

    private function notifyPrsOfContractLink(Contract $contract): void
    {
        if (empty($contract->prs_activity_id)) {
            return;
        }

        $statusName = $contract->approvalStatus?->status_name ?? 'Pending';
        $outcome = in_array($statusName, ['Approved', 'Rejected'], true)
            ? ($statusName === 'Approved' ? 'Won' : 'Loss')
            : 'Follow-up';

        \App\Jobs\NotifyPrsOfContractUpdateJob::dispatch(
            (int) $contract->prs_activity_id,
            (int) $contract->contract_id,
            $statusName,
            $outcome
        );
    }

    private function notifyExternalSubsystems(Contract $contract, string $tsEvent = 'contract.approved'): void
    {
        $statusName = $contract->approvalStatus?->status_name;

        if ($statusName === 'Approved') {
            \App\Jobs\NotifyTsOfContractUpdateJob::dispatch((int) $contract->contract_id, $tsEvent);
        }

        if (empty($contract->prs_activity_id) || !in_array($statusName, ['Approved', 'Rejected'], true)) {
            return;
        }

        $outcome = $statusName === 'Approved' ? 'Won' : 'Loss';

        \App\Jobs\NotifyPrsOfContractUpdateJob::dispatch(
            (int) $contract->prs_activity_id,
            (int) $contract->contract_id,
            $statusName,
            $outcome
        );
    }

    /**
     * Phase 7 (decision #13): generalized nudge — notifies the role(s)
     * currently responsible for the contract. Engine-routed contracts
     * target every role at the instance's current step (type
     * `approval_step_nudge`); legacy contracts keep the exact historic
     * manager-targeted behavior (`manager_approval_request` → Manager,Admin).
     * Rate limiting reuses the legacy per-contract `notify_manager_count`
     * counter (max 2 → 429); the engine resets it on every step advance
     * in ApprovalEngineService::enterStep(), so each step gets a fresh
     * allowance. Both /notify-step (canonical) and /notify-manager (alias)
     * routes point here.
     */
    public function notifyResponsibleRole(Request $request, $id)
    {
        $validated = $request->validate([
            'remark' => 'nullable|string|max:500',
        ]);

        $contract = Contract::where('contract_code', $id)
            ->orWhere('contract_id', is_numeric($id) ? (int) $id : 0)
            ->firstOrFail();

        if ($contract->isExpiredReadOnly()) {
            return response()->json([
                'message' => Contract::EXPIRED_READONLY_MESSAGE,
            ], 422);
        }

        $role = $request->get('auth_role');
        if (in_array($role, ['Sales', 'Employee']) && $contract->created_by !== null && (int) $contract->created_by !== (int) $request->get('auth_id')) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        if ($contract->notify_manager_count >= 2) {
            return response()->json(['message' => 'The manager is already notified, please wait.'], 429);
        }

        $contract->increment('notify_manager_count');

        $authUser = $request->get('auth_user');
        $userName = trim(($authUser['first_name'] ?? '') . ' ' . ($authUser['last_name'] ?? ''));
        if (empty($userName)) {
            $userName = $authUser['username'] ?? 'An Employee';
        }
        $remark = trim((string) ($validated['remark'] ?? ''));

        $instance = ApprovalInstance::where('contract_id', $contract->contract_id)
            ->whereIn('status', ['in_progress', 'revisions_required'])
            ->orderByDesc('run_number')
            ->first();

        $targetRoles = [];
        if ($instance && $instance->current_step_id) {
            $targetRoles = WorkflowStepRole::where('step_id', $instance->current_step_id)
                ->get()
                ->map(fn ($sr) => $this->resolveLiveRoleName($sr))
                ->filter()
                ->unique()
                ->values()
                ->all();
        }

        $contractLabel = \App\Services\NotificationService::contractLabel($contract);
        if (!empty($targetRoles)) {
            $targetRolesStr = implode(',', $targetRoles);
            $type = 'approval_step_nudge';
            $message = "Employee {$userName} is requesting approval on {$contractLabel} — awaiting {$targetRolesStr}.";
            $successMessage = 'Responsible role notified successfully.';
        } else {
            $targetRolesStr = 'Manager,Admin';
            $type = 'manager_approval_request';
            $message = "Employee {$userName} asked for approval on {$contractLabel}.";
            $successMessage = 'Manager notified successfully.';
        }

        if ($remark !== '') {
            $message .= " Note from {$userName}: \"{$remark}\"";
        }

        try {
            app(\App\Services\NotificationService::class)->push(
                (int) $contract->contract_id,
                $type,
                $message,
                $targetRolesStr
            );
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::error("Failed to push notify responsible-role notification: " . $e->getMessage());
            return response()->json(['message' => 'Failed to notify responsible role.'], 500);
        }

        app(\App\Services\AuditLogService::class)->log(
            'approval_step_nudged',
            'Contract',
            (int) $contract->contract_id,
            $request->get('auth_id') ? (int) $request->get('auth_id') : null,
            [],
            [
                'target_roles' => $targetRolesStr,
                'remark'       => $remark !== '' ? $remark : null,
                'count'        => $contract->notify_manager_count,
            ]
        );

        app(RealtimeEventPublisher::class)->publish(
            'approvals',
            'nudged',
            $contract->contract_id,
            $contract->contract_id,
            $request->get('auth_id') ? (int) $request->get('auth_id') : null
        );

        return response()->json([
            'message'     => $successMessage,
            'count'       => $contract->notify_manager_count,
            'targetRoles' => $targetRolesStr,
            'remark'      => $remark !== '' ? $remark : null,
        ]);
    }

    /**
     * Resolve a step role's LIVE current name for notification targeting
     * (the notification service matches target_roles by exact current
     * role name — a renamed role's stale snapshot would reach nobody).
     * Falls back to the snapshot when auth-module is unreachable.
     */
    private function resolveLiveRoleName(WorkflowStepRole $stepRole): ?string
    {
        try {
            $describe = app(\App\Services\RoleProxyService::class)->describeRole((int) $stepRole->auth_role_id);
            if (!empty($describe['current_name'])) {
                return $describe['current_name'];
            }
        } catch (\Exception $e) {
            \Illuminate\Support\Facades\Log::warning('Role name resolution failed, using snapshot', [
                'role_id' => $stepRole->auth_role_id,
            ]);
        }

        return $stepRole->role_name_snapshot;
    }

    /**
     * Legacy alias: /notify-manager behaves identically to /notify-step
     * (same method, same rate limit). Kept so cached frontends and the
     * existing NotifyManagerTest keep working untouched.
     */
    public function notifyManager(Request $request, $id)
    {
        return $this->notifyResponsibleRole($request, $id);
    }

    private function applySalesScope($query, Request $request): void
    {
        $userId = $request->get('auth_id');
        $draftStatusId = ContractApprovalStatus::where('status_name', 'Draft')->value('approval_status_id');
        $query->where(function ($q) use ($userId, $draftStatusId) {
            $q->where('created_by', $userId);
            if ($draftStatusId) {
                $q->orWhere(function ($dq) use ($draftStatusId) {
                    $dq->where('approval_status_id', $draftStatusId)
                        ->where(function ($sq) {
                            $sq->whereNull('created_by')
                                ->orWhereIn('source_system', ['PRS', 'SERMS']);
                        });
                });
            }
        });
    }

    private function salesCanAccessContract(Contract $contract, mixed $userId): bool
    {
        if ((int) $contract->created_by === (int) $userId && $contract->created_by !== null) {
            return true;
        }

        return $contract->approvalStatus?->status_name === 'Draft'
            && ($contract->created_by === null || in_array($contract->source_system, ['PRS', 'SERMS'], true));
    }

    private function applyDefaultContractOrdering($query, string $sortDir = 'desc'): void
    {
        if ($sortDir === 'asc') {
            $query->orderBy('created_at', 'asc')->orderBy('contract_id', 'asc');
            return;
        }

        $query->orderBy('created_at', 'desc')->orderByDesc('contract_id');
    }

    private function externalDraftForbiddenResponse(Contract $contract, mixed $role): ?\Illuminate\Http\JsonResponse
    {
        $contract->loadMissing('approvalStatus');
        if (
            $contract->approvalStatus?->status_name === 'Draft'
            && in_array($contract->source_system, ['PRS', 'SERMS'], true)
            && $this->isManagementOrAdminRole($role ? (string) $role : null)
        ) {
            return response()->json([
                'message' => 'Drafts from PRS or SERMS can only be edited or submitted by an employee or officer.',
            ], 403);
        }

        return null;
    }

    private function isManagementOrAdminRole(?string $role): bool
    {
        return in_array((string) $role, [
            'Manager',
            'Admin',
            'Super Admin',
            'CEO',
            'Finance Manager',
            'Supervisor',
            'IT Admin',
        ], true);
    }
}
