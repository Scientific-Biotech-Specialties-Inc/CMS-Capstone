<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('approval_tasks', function (Blueprint $table) {
            $table->unsignedBigInteger('assigned_override_user_id')->nullable()->after('delegation_id')->index();
            $table->string('override_reason', 500)->nullable()->after('assigned_override_user_id');
            $table->timestamp('escalated_at')->nullable()->after('override_reason');
            $table->unsignedBigInteger('escalated_by')->nullable()->after('escalated_at');
            $table->string('escalation_reason', 500)->nullable()->after('escalated_by');
        });

        Schema::create('role_fallback_rules', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('auth_role_id')->unique();
            $table->string('role_name_snapshot', 120)->nullable();
            $table->unsignedBigInteger('fallback_role_id')->nullable();
            $table->string('fallback_role_name', 120)->nullable();
            $table->unsignedBigInteger('fallback_user_id')->nullable();
            $table->string('fallback_user_name', 160)->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('updated_by')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('role_fallback_rules');

        Schema::table('approval_tasks', function (Blueprint $table) {
            $table->dropIndex(['assigned_override_user_id']);
            $table->dropColumn([
                'assigned_override_user_id',
                'override_reason',
                'escalated_at',
                'escalated_by',
                'escalation_reason',
            ]);
        });
    }
};
