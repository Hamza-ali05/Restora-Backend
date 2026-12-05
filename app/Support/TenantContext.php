<?php

namespace App\Support;

use App\Models\Tenant;
use Closure;
use Throwable;

class TenantContext
{
    protected static ?Tenant $tenant = null;

    public static function set(?Tenant $tenant): void
    {
        static::$tenant = $tenant;
    }

    public static function tenant(): ?Tenant
    {
        return static::$tenant;
    }

    public static function id(): ?string
    {
        return static::$tenant?->id;
    }

    public static function clear(): void
    {
        static::$tenant = null;
    }

    public static function check(): bool
    {
        return static::$tenant !== null;
    }

    /**
     * Run a callback inside a temporary tenant context (jobs, commands, tests).
     *
     * @template TReturn
     *
     * @param  Closure(Tenant): TReturn  $callback
     * @return TReturn
     *
     * @throws Throwable
     */
    public static function run(Tenant $tenant, Closure $callback): mixed
    {
        $previous = static::$tenant;

        static::set($tenant);

        try {
            return $callback($tenant);
        } finally {
            static::set($previous);
        }
    }
}
