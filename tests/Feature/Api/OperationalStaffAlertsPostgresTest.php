<?php

namespace Tests\Feature\Api;

use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\InventoryOperationalAlerts;
use App\Services\InventoryWorkflow;
use App\Services\StaffNotificationInbox;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Tests\TestCase;

class OperationalStaffAlertsPostgresTest extends TestCase
{
    use RefreshDatabase;

    protected function beforeRefreshingDatabase(): void
    {
        $this->assertSame('pgsql', DB::getDriverName(), 'Use a disposable PostgreSQL database.');
    }

    public function test_low_stock_threshold_transitions_are_deduplicated_audited_and_reauthorized(): void
    {
        $clinic = Tenant::where('slug', Tenant::DEFAULT_SLUG)->sole();
        app(TenantContext::class)->run($clinic, function () {
            $allowed = $this->staff(['staff_notifications.view', 'inventory_reports.view']);
            $denied = $this->staff(['staff_notifications.view']);
            $item = DB::table('inventory_items')->insertGetId([
                'tenant_id' => app(TenantContext::class)->requireId(), 'sku' => 'ALERT-ITEM', 'name' => 'Alert item', 'base_unit' => 'each',
            ]);
            DB::table('inventory_items')->where('id', $item)->update(['low_stock_threshold' => '0.000000']);
            $alerts = app(InventoryOperationalAlerts::class);
            $alerts->reconcileItem($item);
            $alerts->reconcileItem($item); // unchanged condition is silent
            $this->assertSame(1, DB::table('staff_notifications')->where('source_id', $item)->count());
            $this->assertSame(1, DB::table('audit_logs')->where('resource_type', 'staff_notifications')->where('action', 'created')->count());
            $this->assertSame(0, app(StaffNotificationInbox::class)->visible($denied)->count());
            $this->assertSame(1, app(StaffNotificationInbox::class)->visible($allowed)->count());

            DB::table('inventory_items')->where('id', $item)->update(['low_stock_threshold' => null]);
            $alerts->reconcileItem($item);
            DB::table('inventory_items')->where('id', $item)->update(['low_stock_threshold' => '0.000000']);
            $alerts->reconcileItem($item);
            $alerts->reconcileItem($item); // processing replay does not duplicate revision 2
            $this->assertSame(2, DB::table('staff_notifications')->where('source_id', $item)->count());
            $this->assertSame(2, (int) DB::table('inventory_item_alert_states')->where('item_id', $item)->value('low_stock_revision'));
            $this->assertSame(2, DB::table('audit_logs')->where('resource_type', 'staff_notifications')->where('action', 'created')->count());

            $allowed->roles()->first()->permissions()->detach(Permission::where('slug', 'inventory_reports.view')->first());
            $this->assertSame(0, app(StaffNotificationInbox::class)->visible($allowed)->count());
            $this->assertSame(2, DB::table('staff_notifications')->where('source_id', $item)->count(), 'Revocation hides rows without erasing the audit trail.');
        });
    }

    public function test_cross_clinic_source_cannot_be_used_to_create_an_operational_alert(): void
    {
        $clinic = Tenant::where('slug', Tenant::DEFAULT_SLUG)->sole();
        $otherClinic = Tenant::factory()->create();
        app(TenantContext::class)->run($clinic, function () use ($otherClinic) {
            $foreignItem = DB::table('inventory_items')->insertGetId([
                'tenant_id' => $otherClinic->id, 'sku' => 'FOREIGN-ITEM', 'name' => 'Foreign item', 'base_unit' => 'each',
            ]);
            try {
                app(StaffNotificationInbox::class)->recordOperational('inventory.low_stock', $foreignItem, 'inventory.low_stock:foreign:1');
                $this->fail('Cross-clinic source was accepted.');
            } catch (InvalidArgumentException $exception) {
                $this->assertSame('Operational notification source is outside the active clinic or patient scope.', $exception->getMessage());
            }
            $this->assertDatabaseCount('staff_notifications', 0);
        });
    }

    public function test_expiring_lot_receipt_and_daily_scan_replay_stay_deduplicated(): void
    {
        $clinic = Tenant::where('slug', Tenant::DEFAULT_SLUG)->sole();
        app(TenantContext::class)->run($clinic, function () {
            $actor = $this->staff(['inventory.record_movements', 'inventory_reports.view', 'staff_notifications.view']);
            $item = DB::table('inventory_items')->insertGetId(['tenant_id' => $clinicId = app(TenantContext::class)->requireId(), 'sku' => 'SOON', 'name' => 'Soon expiring', 'base_unit' => 'each']);
            $location = DB::table('inventory_locations')->insertGetId(['tenant_id' => $clinicId, 'code' => 'MAIN', 'name' => 'Main']);
            $lot = DB::table('inventory_lots')->insertGetId(['tenant_id' => $clinicId, 'item_id' => $item, 'code' => 'LOT-SOON', 'expires_on' => now('UTC')->addDays(1)->toDateString()]);
            $movement = ['item_id' => $item, 'location_id' => $location, 'lot_id' => $lot, 'kind' => 'receipt', 'quantity_delta' => '2', 'reason' => 'Recorded delivery'];
            $key = (string) Str::uuid();
            app(InventoryWorkflow::class)->record($movement, $key, $actor);
            app(InventoryWorkflow::class)->record($movement, $key, $actor);
            app(InventoryOperationalAlerts::class)->reconcileExpiring();
            app(InventoryOperationalAlerts::class)->reconcileExpiring();
            $this->assertSame(1, DB::table('staff_notifications')->where('source_kind', 'inventory_lot')->where('source_id', $lot)->count());
            $this->assertSame(1, (int) DB::table('inventory_lot_alert_states')->where('lot_id', $lot)->value('expiring_revision'));
            $this->assertSame(1, DB::table('audit_logs')->where('resource_type', 'staff_notifications')->where('action', 'created')->count());
        });
    }

    private function staff(array $permissions): User
    {
        $user = User::factory()->create();
        $role = Role::create(['slug' => 'operational-alerts-'.$user->id, 'name' => 'Operational alerts']);
        $user->roles()->attach($role);
        foreach ($permissions as $slug) {
            $role->permissions()->attach(Permission::firstOrCreate(['slug' => $slug], ['name' => $slug]));
        }
        return $user;
    }
}
