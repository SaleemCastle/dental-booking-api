<?php

namespace App\Console\Commands;

use App\Models\Tenant;
use App\Services\InventoryOperationalAlerts;
use App\Tenancy\TenantContext;
use Illuminate\Console\Command;

final class ScanExpiringInventory extends Command
{
    protected $signature = 'inventory:scan-expiring-alerts';
    protected $description = 'Reconcile active clinic inventory lot expiry alerts.';

    public function handle(TenantContext $context): int
    {
        Tenant::where('active', true)->orderBy('id')->each(function (Tenant $tenant) use ($context) {
            $context->run($tenant, function () {
                $alerts = app(InventoryOperationalAlerts::class);
                $alerts->reconcileAllLowStock();
                $alerts->reconcileExpiring();
            });
        });
        return self::SUCCESS;
    }
}
