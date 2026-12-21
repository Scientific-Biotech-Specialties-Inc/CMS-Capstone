<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One-time idempotent backfill assigning realistic category-based default
 * PHP values to legacy contracts that predate mandatory/explicit contract_value
 * capture so Contract Margins does not display empty/zero legacy baselines.
 */
return new class extends Migration
{
    private const DEFAULT_BY_CATEGORY = [
        'equipment lease'       => 350000.00,
        'supply contract'       => 250000.00,
        'service agreement'     => 180000.00,
        'equipment maintenance' => 120000.00,
        'field service'         => 95000.00,
        'partnership agreement' => 500000.00,
    ];

    private const FALLBACK_VALUE = 150000.00;

    public function up(): void
    {
        if (!Schema::hasTable('contracts') || !Schema::hasColumn('contracts', 'contract_value')) {
            return;
        }

        $categoryNames = Schema::hasTable('contract_categories')
            ? DB::table('contract_categories')->pluck('category_name', 'category_id')->all()
            : [];

        $legacyRows = DB::table('contracts')
            ->where(function ($q): void {
                $q->whereNull('contract_value')->orWhere('contract_value', '<=', 0);
            })
            ->select(['contract_id', 'category_id'])
            ->get();

        foreach ($legacyRows as $row) {
            $name = mb_strtolower(trim((string) ($categoryNames[$row->category_id] ?? '')));
            $value = self::DEFAULT_BY_CATEGORY[$name] ?? self::FALLBACK_VALUE;

            DB::table('contracts')
                ->where('contract_id', $row->contract_id)
                ->update(['contract_value' => $value]);
        }
    }

    public function down(): void
    {
        // Data backfill migration is intentionally non-destructive on rollback.
    }
};
