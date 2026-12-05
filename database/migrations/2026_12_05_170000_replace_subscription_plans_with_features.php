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
        Schema::create('features', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description')->nullable();
            $table->decimal('price_monthly', 12, 2);
            $table->decimal('price_yearly', 12, 2);
            $table->char('currency', 3)->default('PKR');
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('tenant_feature', function (Blueprint $table) {
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->foreignUuid('feature_id')->constrained('features')->restrictOnDelete();
            $table->primary(['tenant_id', 'feature_id']);
        });

        $mvpId = (string) Str::uuid();
        $now = now();

        DB::table('features')->insert([
            'id' => $mvpId,
            'name' => 'MVP',
            'slug' => 'mvp',
            'description' => 'Full Restora product — menu, floor, orders, kitchen, inventory, staff, and related operational tools.',
            'price_monthly' => 15000,
            'price_yearly' => 150000,
            'currency' => 'PKR',
            'is_active' => true,
            'sort_order' => 0,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $tenantIds = DB::table('tenant_subscriptions')
            ->distinct()
            ->pluck('tenant_id');

        foreach ($tenantIds as $tenantId) {
            DB::table('tenant_feature')->insertOrIgnore([
                'tenant_id' => $tenantId,
                'feature_id' => $mvpId,
            ]);
        }

        Schema::table('tenant_subscriptions', function (Blueprint $table) {
            $table->dropForeign(['subscription_plan_id']);
            $table->dropColumn('subscription_plan_id');
        });

        Schema::dropIfExists('subscription_plans');
    }

    public function down(): void
    {
        Schema::create('subscription_plans', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('slug')->unique();
            $table->decimal('price_monthly', 12, 2);
            $table->decimal('price_yearly', 12, 2)->default(0);
            $table->string('currency', 3)->default('PKR');
            $table->json('features')->nullable();
            $table->decimal('default_discount_percent', 5, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        $planId = (string) Str::uuid();
        $now = now();

        DB::table('subscription_plans')->insert([
            'id' => $planId,
            'name' => 'MVP',
            'slug' => 'mvp',
            'price_monthly' => 15000,
            'price_yearly' => 150000,
            'currency' => 'PKR',
            'features' => json_encode(['Full Restora product']),
            'default_discount_percent' => 0,
            'is_active' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        Schema::table('tenant_subscriptions', function (Blueprint $table) use ($planId) {
            $table->foreignUuid('subscription_plan_id')->nullable()->after('tenant_id')
                ->constrained('subscription_plans')->restrictOnDelete();
        });

        DB::table('tenant_subscriptions')->update(['subscription_plan_id' => $planId]);

        Schema::dropIfExists('tenant_feature');
        Schema::dropIfExists('features');
    }
};