<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('playbook_clauses', function (Blueprint $table): void {
            $table->text('last_edit_remark')->nullable()->after('is_active');
            $table->unsignedBigInteger('updated_by')->nullable()->after('last_edit_remark');
            $table->string('updated_by_name', 255)->nullable()->after('updated_by');
        });
    }

    public function down(): void
    {
        Schema::table('playbook_clauses', function (Blueprint $table): void {
            $table->dropColumn(['last_edit_remark', 'updated_by', 'updated_by_name']);
        });
    }
};
