<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->decimal('price_yearly', 12, 2)->default(0)->after('price_monthly');
            $table->decimal('default_discount_percent', 5, 2)->default(0)->after('features');
        });

        Schema::table('tenant_subscriptions', function (Blueprint $table) {
            $table->string('billing_period', 16)->default('monthly')->after('subscription_plan_id');
            $table->decimal('discount_percent', 5, 2)->default(0)->after('billing_period');
            $table->decimal('amount', 12, 2)->default(0)->after('discount_percent');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_subscriptions', function (Blueprint $table) {
            $table->dropColumn(['billing_period', 'discount_percent', 'amount']);
        });

        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->dropColumn(['price_yearly', 'default_discount_percent']);
        });
    }
};
