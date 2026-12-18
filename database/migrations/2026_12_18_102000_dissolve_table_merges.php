<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Table merging was removed from the product: release every merged table so each QR works on its own again.
     */
    public function up(): void
    {
        DB::table('dining_tables')
            ->whereNotNull('merged_into_table_id')
            ->update(['merged_into_table_id' => null, 'merged_at' => null]);
    }

    public function down(): void
    {
        // Irreversible data cleanup.
    }
};
