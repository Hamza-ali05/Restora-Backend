<?php

namespace Tests\Unit;

use App\Models\Tenant;
use App\Support\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantContextRunTest extends TestCase
{
    use RefreshDatabase;

    public function test_run_sets_context_and_restores_previous(): void
    {
        $first = Tenant::factory()->create(['slug' => 'first']);
        $second = Tenant::factory()->create(['slug' => 'second']);

        TenantContext::set($first);

        $seen = TenantContext::run($second, function (Tenant $tenant): string {
            $this->assertTrue(TenantContext::check());
            $this->assertSame($tenant->id, TenantContext::id());

            return $tenant->slug;
        });

        $this->assertSame('second', $seen);
        $this->assertSame($first->id, TenantContext::id());
    }

    public function test_run_restores_previous_context_after_exception(): void
    {
        $first = Tenant::factory()->create(['slug' => 'alpha']);
        $second = Tenant::factory()->create(['slug' => 'beta']);

        TenantContext::set($first);

        try {
            TenantContext::run($second, function (): void {
                throw new \RuntimeException('boom');
            });
            $this->fail('Expected exception was not thrown.');
        } catch (\RuntimeException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertSame($first->id, TenantContext::id());
    }
}
