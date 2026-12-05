<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('menu_addons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('name', 160);
            $table->decimal('price', 10, 2);
            $table->string('currency', 3)->default('PKR');
            $table->boolean('is_available')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->index(['tenant_id', 'is_available']);
            $table->index(['tenant_id', 'sort_order']);
        });

        Schema::create('menu_item_addon', function (Blueprint $table) {
            $table->foreignUuid('menu_item_id')->constrained('menu_items')->cascadeOnDelete();
            $table->foreignUuid('menu_addon_id')->constrained('menu_addons')->cascadeOnDelete();
            $table->primary(['menu_item_id', 'menu_addon_id']);
        });

        Schema::create('order_item_addons', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('order_item_id')->constrained('order_items')->cascadeOnDelete();
            $table->foreignUuid('menu_addon_id')->nullable()->constrained('menu_addons')->nullOnDelete();
            $table->string('name', 160);
            $table->decimal('unit_price', 10, 2);
            $table->timestamps();

            $table->index(['order_item_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_item_addons');
        Schema::dropIfExists('menu_item_addon');
        Schema::dropIfExists('menu_addons');
    }
};
