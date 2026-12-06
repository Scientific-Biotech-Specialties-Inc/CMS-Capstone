<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workflows', function (Blueprint $table): void {
            $table->text('edit_remark')->nullable()->after('resubmit_mode');
            $table->unsignedBigInteger('updated_by')->nullable()->after('created_by');
        });

        Schema::table('approval_instances', function (Blueprint $table): void {
            $table->text('restart_reason')->nullable()->after('status');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement(
                "ALTER TABLE approval_instances MODIFY COLUMN status ENUM('in_progress', 'approved', 'revisions_required', 'superseded') NOT NULL DEFAULT 'in_progress'"
            );
        } else {
            Schema::table('approval_instances', function (Blueprint $table): void {
                $table->string('status', 32)->default('in_progress')->change();
            });
        }
    }

    public function down(): void
    {
        if (DB::getDriverName() === 'mysql') {
            DB::statement("UPDATE approval_instances SET status = 'revisions_required' WHERE status = 'superseded'");
            DB::statement(
                "ALTER TABLE approval_instances MODIFY COLUMN status ENUM('in_progress', 'approved', 'revisions_required') NOT NULL DEFAULT 'in_progress'"
            );
        }

        Schema::table('approval_instances', function (Blueprint $table): void {
            $table->dropColumn('restart_reason');
        });

        Schema::table('workflows', function (Blueprint $table): void {
            $table->dropColumn(['edit_remark', 'updated_by']);
        });
    }
};
