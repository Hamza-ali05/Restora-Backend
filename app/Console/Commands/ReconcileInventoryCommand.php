<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\Inventory\StockService;
use App\Support\TenantContext;
use Illuminate\Console\Command;

class ReconcileInventoryCommand extends Command
{
    protected $signature = 'inventory:reconcile {--tenant= : Tenant slug} {--fix : Align current_quantity to ledger sum}';

    protected $description = 'Report (and optionally fix) inventory quantity drift vs stock ledger';

    public function handle(StockService $stock): int
    {
        $slug = $this->option('tenant');
        $fix = (bool) $this->option('fix');

        $tenants = Tenant::query()
            ->when(is_string($slug) && $slug !== '', fn ($q) => $q->where('slug', $slug))
            ->orderBy('slug')
            ->get();

        if ($tenants->isEmpty()) {
            $this->warn('No tenants found.');

            return self::FAILURE;
        }

        $totalDrift = 0;

        foreach ($tenants as $tenant) {
            TenantContext::run($tenant, function () use ($tenant, $stock, $fix, &$totalDrift) {
                $report = $stock->reconcile($tenant, $fix);

                if ($report === []) {
                    $this->info("[{$tenant->slug}] zero drift");

                    return;
                }

                $totalDrift += count($report);
                $this->warn("[{$tenant->slug}] ".count($report).' item(s) with drift:');
                foreach ($report as $row) {
                    $status = $row['fixed'] ? 'fixed' : 'drift';
                    $this->line("  {$row['sku']}: stored={$row['stored']} ledger={$row['ledger']} ({$status})");
                }
            });
        }

        if ($totalDrift === 0) {
            $this->info('Reconcile complete: zero drift across all checked tenants.');
        } else {
            $this->warn("Reconcile complete: {$totalDrift} drifted item(s)".($fix ? ' fixed.' : '. Re-run with --fix to align.'));
        }

        return self::SUCCESS;
    }
}
