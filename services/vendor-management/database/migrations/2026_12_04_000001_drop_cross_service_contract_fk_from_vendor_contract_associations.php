<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * In production microservice deployments, contracts live in `cms_contract_management`
 * rather than `cms_vendor_management`. Keeping a database-level foreign key from
 * `vendor_contract_associations.contract_id` to local `contracts.contract_id` causes
 * every cross-service insert in production to fail with FK error 1452.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('vendor_contract_associations')) {
            return;
        }

        $driver = DB::getDriverName();

        if ($driver === 'mysql' || $driver === 'mariadb') {
            $constraints = DB::select(
                'SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
                 WHERE TABLE_SCHEMA = DATABASE()
                   AND TABLE_NAME = ?
                   AND COLUMN_NAME = ?
                   AND REFERENCED_TABLE_NAME IS NOT NULL',
                ['vendor_contract_associations', 'contract_id']
            );

            foreach ($constraints as $constraint) {
                $name = $constraint->CONSTRAINT_NAME ?? null;
                if ($name) {
                    DB::statement("ALTER TABLE `vendor_contract_associations` DROP FOREIGN KEY `{$name}`");
                }
            }

            return;
        }

        try {
            Schema::table('vendor_contract_associations', function (Blueprint $table): void {
                $table->dropForeign(['contract_id']);
            });
        } catch (\Throwable) {
            // Foreign key may already be absent in split-DB schemas.
        }
    }

    public function down(): void
    {
        // Intentionally omitted: re-attaching a cross-database FK fails when `contracts` lives in another schema.
    }
};
