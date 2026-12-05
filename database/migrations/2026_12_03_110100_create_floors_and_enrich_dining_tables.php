<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('floors', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name');
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->index(['tenant_id', 'sort_order']);
            $table->index(['tenant_id', 'created_at']);
        });

        Schema::table('dining_tables', function (Blueprint $table) {
            $table->foreignUuid('floor_id')->nullable()->after('tenant_id')->constrained('floors')->restrictOnDelete();
            $table->string('status')->default('available')->after('is_active');
            $table->timestamp('status_changed_at')->nullable()->after('status');
        });

        $now = now();

        $tenants = DB::table('tenants')->select('id')->get();
        foreach ($tenants as $tenant) {
            $floorId = (string) Str::uuid();
            DB::table('floors')->insert([
                'id' => $floorId,
                'tenant_id' => $tenant->id,
                'name' => 'Main Floor',
                'sort_order' => 0,
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
                'deleted_at' => null,
            ]);

            DB::table('dining_tables')
                ->where('tenant_id', $tenant->id)
                ->update([
                    'floor_id' => $floorId,
                    'status' => 'available',
                    'status_changed_at' => $now,
                ]);
        }

        // floor_id stays nullable at the DB layer for SQLite-friendly migrations;
        // Form Requests and create paths always require it after backfill.
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->unique(['tenant_id', 'floor_id', 'label'], 'dining_tables_tenant_floor_label_unique');
            $table->index(['tenant_id', 'floor_id', 'status'], 'dining_tables_tenant_floor_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->dropUnique('dining_tables_tenant_floor_label_unique');
            $table->dropIndex('dining_tables_tenant_floor_status_index');
            $table->dropConstrainedForeignId('floor_id');
            $table->dropColumn(['status', 'status_changed_at']);
        });

        Schema::dropIfExists('floors');
    }
};
