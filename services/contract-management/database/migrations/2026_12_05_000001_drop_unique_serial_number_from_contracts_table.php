<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->dropIndexIfExists(
            'contracts',
            'contracts_serial_number_unique',
            fn (Blueprint $table) => $table->dropUnique(['serial_number'])
        );

        $this->addIndexIfMissing(
            'contracts',
            'contracts_serial_number_index',
            fn (Blueprint $table) => $table->index('serial_number', 'contracts_serial_number_index')
        );
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $this->dropIndexIfExists(
            'contracts',
            'contracts_serial_number_index',
            fn (Blueprint $table) => $table->dropIndex('contracts_serial_number_index')
        );

        $this->addIndexIfMissing(
            'contracts',
            'contracts_serial_number_unique',
            fn (Blueprint $table) => $table->unique('serial_number')
        );
    }

    private function addIndexIfMissing(string $tableName, string $indexName, callable $callback): void
    {
        if ($this->indexExists($tableName, $indexName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($callback) {
            $callback($table);
        });
    }

    private function dropIndexIfExists(string $tableName, string $indexName, callable $callback): void
    {
        if (! $this->indexExists($tableName, $indexName)) {
            return;
        }

        Schema::table($tableName, function (Blueprint $table) use ($callback) {
            $callback($table);
        });
    }

    private function indexExists(string $tableName, string $indexName): bool
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();

        if ($driver === 'sqlite') {
            $results = DB::select("PRAGMA index_list({$tableName})");
            foreach ($results as $row) {
                if ($row->name === $indexName) {
                    return true;
                }
            }
            return false;
        }

        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::raw('DATABASE()'))
            ->where('table_name', $tableName)
            ->where('index_name', $indexName)
            ->exists();
    }
};
