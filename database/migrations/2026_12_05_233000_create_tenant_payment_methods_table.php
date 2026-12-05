<?php

use App\Enums\PaymentMethod;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_payment_methods', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->string('method', 32);
            $table->string('label', 80);
            $table->string('icon', 32);
            $table->boolean('is_active')->default(true);
            $table->unsignedInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'method']);
            $table->index(['tenant_id', 'is_active', 'sort_order']);
        });

        $now = now();
        $rows = [];
        foreach (DB::table('tenants')->pluck('id') as $tenantId) {
            foreach (PaymentMethod::catalog() as $index => $method) {
                $rows[] = [
                    'id' => (string) Str::uuid(),
                    'tenant_id' => $tenantId,
                    'method' => $method->value,
                    'label' => $method->label(),
                    'icon' => $method->iconKey(),
                    'is_active' => true,
                    'sort_order' => $index,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }
        if ($rows !== []) {
            DB::table('tenant_payment_methods')->insert($rows);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_payment_methods');
    }
};
