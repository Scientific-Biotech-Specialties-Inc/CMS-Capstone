<?php

namespace App\Models;

use App\Casts\EncryptedCast;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use MongoDB\Laravel\Eloquent\HybridRelations;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Builder;
use Carbon\Carbon;

class Contract extends Model
{
    use HasFactory, HybridRelations;

    protected $table = 'contracts';
    protected $primaryKey = 'contract_id';

    protected $fillable = [
        'contract_code',
        'category_id',
        'supplier_id',
        'approval_status_id',
        'workflow_status_id',
        'bp_name',
        'sbu_number',
        'item_code',
        'description',
        'serial_number',
        'sbsi_branch',
        'equipment_name',
        'brand',
        'model',
        'equipment_items',
        'region_id',
        'start_date',
        'end_date',
        'contract_value',
        'created_by',
        'prs_activity_id',
        'source_system',
        'source_reference_id',
        'supporting_expense_summary',
        'product_id',
        'product_snapshot',
        'prs_institution_id',
        'prs_branch_id',
        'notify_manager_count',
        'rejection_reason',
        'execution_required',
        'execution_draft_id',
        'signed_document_id',
        'notarized_document_id',
        'revision_paused_at',
        'internal_approved_at',
    ];

    protected $casts = [
        'bp_name' => EncryptedCast::class,
        'description' => EncryptedCast::class,
        'start_date' => 'date',
        'end_date' => 'date',
        'contract_value' => 'decimal:2',
        'prs_activity_id' => 'integer',
        'product_snapshot' => 'array',
        'equipment_items' => 'array',
        'execution_required' => 'boolean',
        'revision_paused_at' => 'datetime',
        'internal_approved_at' => 'datetime',
        'supporting_expense_summary' => 'array',
    ];

    public function scopeActive($query)
    {
        return $query->where('approval_status_id', 2)
            ->where(function ($q) {
                $q->whereNull('end_date')
                    ->orWhere('end_date', '>=', now()->toDateString());
            });
    }

    public static function generateUniqueContractCode(): string
    {
        $characters = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
        do {
            $rand = '';
            for ($i = 0; $i < 6; $i++) {
                $rand .= $characters[random_int(0, strlen($characters) - 1)];
            }
            $code = 'CTR-' . $rand;
        } while (static::where('contract_code', $code)->exists());

        return $code;
    }

    protected static function booted()
    {
        static::creating(function ($contract) {
            if (empty($contract->contract_code)) {
                $contract->contract_code = static::generateUniqueContractCode();
            }
        });

        static::deleting(function ($contract) {
            $associatedDocs = Document::where('contract_id', $contract->contract_id)->get();
            foreach ($associatedDocs as $doc) {
                if ($doc->file_path) {
                    $disk = config('filesystems.default', 'local');
                    \Illuminate\Support\Facades\Storage::disk($disk)->delete($doc->file_path);
                }
                $doc->delete();
            }
        });
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ContractCategory::class, 'category_id', 'category_id');
    }

    public function approvalStatus(): BelongsTo
    {
        return $this->belongsTo(ContractApprovalStatus::class, 'approval_status_id', 'approval_status_id');
    }

    public function workflowStatus(): BelongsTo
    {
        return $this->belongsTo(ContractStatus::class, 'workflow_status_id', 'status_id');
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(ContractRegion::class, 'region_id', 'region_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class, 'product_id', 'id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class, 'contract_id', 'contract_id');
    }

    public function executionEvents(): HasMany
    {
        return $this->hasMany(ContractExecutionEvent::class, 'contract_id', 'contract_id');
    }

    public function approvalInstances(): HasMany
    {
        return $this->hasMany(ApprovalInstance::class, 'contract_id', 'contract_id');
    }

    public function pendingApprovalInstances(): HasMany
    {
        return $this->approvalInstances()->awaitingOutcome();
    }

    public const EXPIRED_READONLY_MESSAGE = 'This contract has expired and is read-only. Use Renew as Draft to create a new contract.';

    /**
     * Returns true when a non-Draft contract's end_date has already passed,
     * regardless of approval status or execution stage.
     */
    public function isExpiredReadOnly(): bool
    {
        if (!$this->end_date) {
            return false;
        }
        $statusName = $this->relationLoaded('approvalStatus')
            ? $this->approvalStatus?->status_name
            : ContractApprovalStatus::where('approval_status_id', $this->approval_status_id)->value('status_name');

        if ($statusName === 'Draft') {
            return false;
        }

        return $this->end_date->copy()->startOfDay()->lt(Carbon::today());
    }

    public function scopeDateMonitored(Builder $query): Builder
    {
        return $query->where('approval_status_id', 2)->where(function (Builder $query): void {
            $query->where('execution_required', false)->orWhereNotNull('signed_document_id');
        });
    }

    public function scopePendingExecution(Builder $query): Builder
    {
        return $query->where('approval_status_id', 2)
            ->where('execution_required', true)->whereNull('signed_document_id');
    }

    /**
     * Get the contract's lifecycle status.
     *
     * NOTE: This is intentionally kept out of $appends to prevent it from being
     * serialized automatically into audit log snapshots (toArray() calls).
     * It must be explicitly mapped in controllers/resources where needed.
     */
    protected function lifecycleStatus(): Attribute
    {
        return Attribute::make(
            get: function (): string {
                if ($this->execution_required && (int) $this->approval_status_id === 2 && !$this->signed_document_id) {
                    return 'pending_execution';
                }
                if ($this->approval_status_id !== null && (int)$this->approval_status_id !== 2) {
                    return 'inactive';
                }

                if (!$this->end_date) {
                    return 'active';
                }

                $days = (int) Carbon::today()->diffInDays($this->end_date, false);

                return match (true) {
                    $days < 0 => 'expired',
                    $days <= 30 => 'expiring',
                    default => 'active',
                };
            }
        );
    }

    public function resolveProductCategory(): ?string
    {
        $snapshot = is_array($this->product_snapshot) ? $this->product_snapshot : [];
        $raw = $this->product?->category
            ?? ($snapshot['category'] ?? null)
            ?? ($snapshot['products'][0]['category'] ?? null);

        $trimmed = is_string($raw) ? trim($raw) : '';

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * Derive the TS item type (Machine, Software, Service) from existing contract
     * and product metadata so legacy contracts need no schema migration.
     */
    public function resolveItemType(): string
    {
        return $this->resolveItemTypeFor(
            $this->resolveProductCategory(),
            $this->equipment_name,
            $this->brand,
            $this->model,
            $this->description,
            $this->serial_number
        );
    }

    public function resolveItemTypeFor(
        ?string $productCategory,
        ?string $equipmentName,
        ?string $brand,
        ?string $model,
        ?string $description = null,
        ?string $serialNumber = null
    ): string {
        $normalizedCategory = strtolower(trim((string) $productCategory));
        if ($normalizedCategory !== '') {
            if (preg_match('/\b(software|lis|saas|license|application)\b/', $normalizedCategory) === 1) {
                return 'Software';
            }
            if (preg_match('/\b(service|maintenance|calibration|repair|support)\b/', $normalizedCategory) === 1) {
                return 'Service';
            }
            if (preg_match('/\b(machine|equipment|hardware|analyzer|instrument|device)\b/', $normalizedCategory) === 1) {
                return 'Machine';
            }
        }

        $searchable = strtolower(implode(' ', array_filter([
            $equipmentName,
            $brand,
            $model,
            $description,
        ])));
        if ($searchable !== '' && preg_match('/\b(software|lis|middleware|saas|license|subscription|bbis|information system)\b/', $searchable) === 1) {
            return 'Software';
        }

        if (in_array($this->category?->category_name, ['Service Agreement', 'Equipment Maintenance', 'Field Service'], true)) {
            return 'Service';
        }

        if ($equipmentName || $serialNumber || $brand || $model) {
            return 'Machine';
        }

        return 'Service';
    }

    /**
     * Expand all equipment/product items on this contract into Spec 3.1 TS payloads.
     *
     * @return array<int, array<string, mixed>>
     */
    public function toTsEquipmentItems(): array
    {
        $snapshot = is_array($this->product_snapshot) ? $this->product_snapshot : [];
        $snapshotProducts = [];
        if (isset($snapshot['products']) && is_array($snapshot['products'])) {
            $snapshotProducts = array_values(array_filter($snapshot['products'], 'is_array'));
        } elseif ($snapshot !== [] && !isset($snapshot['primary'])) {
            $snapshotProducts = [$snapshot];
        }

        $rawItems = is_array($this->equipment_items)
            ? array_values(array_filter($this->equipment_items, 'is_array'))
            : [];

        $itemCount = max(count($rawItems), count($snapshotProducts), 1);
        $contractCode = $this->contract_code ?? ('CTR-' . str_pad((string) $this->contract_id, 5, '0', STR_PAD_LEFT));
        $branch = $this->sbsi_branch ?: 'Main Office';
        $region = $this->region?->region_name;
        $categoryName = $this->category?->category_name;
        $approvalStatus = $this->approvalStatus?->status_name;
        $lifecycleStatus = $this->lifecycle_status;
        $startDate = $this->start_date?->toDateString();
        $endDate = $this->end_date?->toDateString();
        $updatedAt = $this->updated_at?->toIso8601String();

        $clean = static function (mixed $val): ?string {
            $trimmed = trim((string) ($val ?? ''));

            return $trimmed !== '' ? $trimmed : null;
        };

        $formatted = [];
        for ($idx = 0; $idx < $itemCount; $idx++) {
            $isFirst = $idx === 0;
            $row = $rawItems[$idx] ?? [];
            $snap = $snapshotProducts[$idx] ?? [];

            $equipmentName = $clean($row['equipment_name'] ?? $row['product_name'] ?? $snap['product_name'] ?? $snap['name'] ?? ($isFirst ? $this->equipment_name : null));
            $brand = $clean($row['brand'] ?? $snap['brand'] ?? ($isFirst ? ($this->brand ?? $this->product?->brand) : null));
            $model = $clean($row['model'] ?? $snap['model'] ?? ($isFirst ? ($this->model ?? $this->product?->model) : null));
            $manufacturer = $clean($row['manufacturer'] ?? $snap['manufacturer'] ?? ($isFirst ? $this->product?->manufacturer : null));
            $itemCode = $clean($row['item_code'] ?? $row['product_code'] ?? $snap['item_code'] ?? $snap['product_code'] ?? ($isFirst ? $this->item_code : null));
            $serialNumber = $clean($row['serial_number'] ?? $snap['serial_number'] ?? ($isFirst ? $this->serial_number : null));
            $sbuNumber = $clean($row['sbu_number'] ?? $snap['sbu_number'] ?? $this->sbu_number);
            $sbu = $row['sbu'] ?? $snap['sbu'] ?? ($isFirst ? $this->product?->sbu : null) ?? Product::parseSbuInt($sbuNumber);
            $productId = $snap['id'] ?? $snap['product_id'] ?? ($isFirst ? $this->product_id : null);
            $productCategory = $clean($row['category'] ?? $snap['category'] ?? ($isFirst ? $this->resolveProductCategory() : null));

            $formatted[] = [
                'equipment_uid'    => $isFirst ? "EQP-{$this->contract_id}" : "EQP-{$this->contract_id}-" . ($idx + 1),
                'product_id'       => $productId !== null ? (int) $productId : null,
                'contract_id'      => $this->contract_id,
                'contract_code'    => $contractCode,
                'equipment_name'   => $equipmentName,
                'manufacturer'     => $manufacturer,
                'brand'            => $brand,
                'model'            => $model,
                'serial_number'    => $serialNumber,
                'item_code'        => $itemCode,
                'sbu'              => $sbu !== null ? (int) $sbu : null,
                'sbu_number'       => $sbuNumber,
                'description'      => $this->description,
                'category'         => $categoryName,
                'item_type'        => $this->resolveItemTypeFor($productCategory, $equipmentName, $brand, $model, $itemCount === 1 ? $this->description : null, $serialNumber),
                'product_category' => $productCategory,
                'sbsi_branch'      => $branch,
                'region'           => $region,
                'approval_status'  => $approvalStatus,
                'lifecycle_status' => $lifecycleStatus,
                'start_date'       => $startDate,
                'end_date'         => $endDate,
                'updated_at'       => $updatedAt,
            ];
        }

        return $formatted;
    }
}
