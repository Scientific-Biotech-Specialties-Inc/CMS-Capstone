<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('documents')) {
            return;
        }

        Schema::table('documents', function (Blueprint $table) {
            if (!Schema::hasColumn('documents', 'content_sha256')) {
                $table->string('content_sha256', 64)->nullable();
            }
            if (!Schema::hasColumn('documents', 'digital_signature')) {
                $table->string('digital_signature', 128)->nullable();
            }
            if (!Schema::hasColumn('documents', 'signature_algorithm')) {
                $table->string('signature_algorithm', 32)->nullable();
            }
            if (!Schema::hasColumn('documents', 'digital_signature_meta')) {
                $table->json('digital_signature_meta')->nullable();
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('documents')) {
            return;
        }

        Schema::table('documents', function (Blueprint $table) {
            foreach (['content_sha256', 'digital_signature', 'signature_algorithm', 'digital_signature_meta'] as $column) {
                if (Schema::hasColumn('documents', $column)) {
                    $table->dropColumn($column);
                }
            }
        });
    }
};
