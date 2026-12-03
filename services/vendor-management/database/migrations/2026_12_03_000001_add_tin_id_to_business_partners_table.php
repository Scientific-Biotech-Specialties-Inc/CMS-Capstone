<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('business_partners', function (Blueprint $table): void {
            if (!Schema::hasColumn('business_partners', 'tin_id')) {
                $table->string('tin_id', 100)->nullable()->index()->after('bp_code');
            }
        });
    }

    public function down(): void
    {
        Schema::table('business_partners', function (Blueprint $table): void {
            if (Schema::hasColumn('business_partners', 'tin_id')) {
                $table->dropIndex(['tin_id']);
                $table->dropColumn('tin_id');
            }
        });
    }
};
