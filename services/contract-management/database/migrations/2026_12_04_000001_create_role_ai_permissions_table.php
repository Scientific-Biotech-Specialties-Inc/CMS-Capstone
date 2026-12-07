<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_ai_permissions', function (Blueprint $table) {
            $table->id();
            $table->string('role_name', 100);
            $table->string('permission_slug', 100);
            $table->timestamps();

            $table->unique(['role_name', 'permission_slug']);
        });

        $now = now();
        DB::table('role_ai_permissions')->insertOrIgnore([
            [
                'role_name' => 'Sales',
                'permission_slug' => 'cms.ai.ocr',
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'role_name' => 'Sales',
                'permission_slug' => 'cms.ai.contract_generator',
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('role_ai_permissions');
    }
};
