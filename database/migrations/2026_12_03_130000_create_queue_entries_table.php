<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('queue_entries', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('queue_token')->unique();
            $table->uuid('client_token')->nullable()->index();
            $table->unsignedTinyInteger('party_size');
            $table->string('guest_name')->nullable();
            $table->string('guest_phone')->nullable();
            $table->string('status')->default('waiting');
            $table->foreignUuid('assigned_table_id')
                ->nullable()
                ->constrained('dining_tables')
                ->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('seated_at')->nullable();
            $table->timestamp('hold_expires_at')->nullable();
            $table->unsignedSmallInteger('estimated_wait_minutes_min')->nullable();
            $table->unsignedSmallInteger('estimated_wait_minutes_max')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'created_at']);
            $table->index(['tenant_id', 'client_token', 'status']);
        });

        Schema::table('table_sessions', function (Blueprint $table) {
            $table->foreignUuid('queue_entry_id')
                ->nullable()
                ->after('dining_table_id')
                ->constrained('queue_entries')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('table_sessions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('queue_entry_id');
        });

        Schema::dropIfExists('queue_entries');
    }
};
