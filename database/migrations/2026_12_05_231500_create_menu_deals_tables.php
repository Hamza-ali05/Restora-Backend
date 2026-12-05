<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_deals', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name', 160);
            $table->text('description')->nullable();
            $table->decimal('price', 10, 2);
            $table->string('currency', 3)->default('PKR');
            $table->boolean('is_available')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'is_available']);
            $table->index(['tenant_id', 'sort_order']);
        });

        Schema::create('menu_deal_item', function (Blueprint $table) {
            $table->foreignUuid('menu_deal_id')->constrained('menu_deals')->cascadeOnDelete();
            $table->foreignUuid('menu_item_id')->constrained('menu_items')->cascadeOnDelete();
            $table->primary(['menu_deal_id', 'menu_item_id']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignUuid('menu_deal_id')
                ->nullable()
                ->after('menu_item_id')
                ->constrained('menu_deals')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('menu_deal_id');
        });
        Schema::dropIfExists('menu_deal_item');
        Schema::dropIfExists('menu_deals');
    }
};
