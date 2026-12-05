<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->foreignUuid('merged_into_table_id')
                ->nullable()
                ->after('status_changed_at')
                ->constrained('dining_tables')
                ->nullOnDelete();
            $table->timestamp('merged_at')->nullable()->after('merged_into_table_id');
            $table->index(['tenant_id', 'merged_into_table_id']);
        });
    }

    public function down(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->dropConstrainedForeignId('merged_into_table_id');
            $table->dropColumn('merged_at');
        });
    }
};
