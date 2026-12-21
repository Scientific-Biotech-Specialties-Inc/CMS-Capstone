<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('backup_settings')) {
            Schema::create('backup_settings', function (Blueprint $table) {
                $table->id();
                $table->boolean('enabled')->default(true);
                $table->unsignedTinyInteger('full_backup_day')->default(1);
                $table->string('full_backup_time', 5)->default('02:00');
                $table->boolean('differential_enabled')->default(true);
                $table->string('differential_time', 5)->default('02:00');
                $table->unsignedInteger('retention_days')->default(90);
                $table->string('timezone', 64)->default('Asia/Manila');
                $table->unsignedBigInteger('updated_by')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('database_backups')) {
            Schema::create('database_backups', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->string('type', 20); // full | differential
                $table->string('trigger', 20)->default('manual'); // manual | scheduled
                $table->string('status', 20)->default('completed'); // completed | failed
                $table->unsignedBigInteger('base_backup_id')->nullable();
                $table->string('storage_disk', 40)->default('local');
                $table->string('file_path')->nullable();
                $table->string('file_name')->nullable();
                $table->unsignedBigInteger('file_size')->default(0);
                $table->string('sha256', 64)->nullable();
                $table->json('tables_included')->nullable();
                $table->unsignedInteger('record_count')->default(0);
                $table->text('error_message')->nullable();
                $table->unsignedBigInteger('created_by')->nullable();
                $table->timestamp('completed_at')->nullable();
                $table->timestamps();

                $table->index(['type', 'status', 'completed_at']);
                $table->foreign('base_backup_id')
                    ->references('id')
                    ->on('database_backups')
                    ->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('database_backups');
        Schema::dropIfExists('backup_settings');
    }
};
