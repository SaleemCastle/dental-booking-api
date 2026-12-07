<?php

namespace App\Services;

use App\Tenancy\TenantContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class InventoryOperationalAlerts
{
    public function __construct(private readonly TenantContext $tenant, private readonly StaffNotificationInbox $inbox) {}

    public function reconcileItem(int $itemId, ?int $actorId = null): void
    {
        $tenantId = $this->tenant->requireId();
        DB::transaction(function () use ($tenantId, $itemId, $actorId) {
            $item = DB::table('inventory_items')->where('tenant_id', $tenantId)->where('id', $itemId)->lockForUpdate()->first();
            if (! $item) return;
            DB::table('inventory_item_alert_states')->insertOrIgnore(['tenant_id' => $tenantId, 'item_id' => $itemId]);
            $state = DB::table('inventory_item_alert_states')->where('tenant_id', $tenantId)->where('item_id', $itemId)->lockForUpdate()->first();
            $today = Carbon::now('UTC')->toDateString();
            $qty = DB::table('inventory_movements as m')->leftJoin('inventory_lots as l', function ($join) {
                $join->on('l.tenant_id', '=', 'm.tenant_id')->on('l.item_id', '=', 'm.item_id')->on('l.id', '=', 'm.lot_id');
            })->where('m.tenant_id', $tenantId)->where('m.item_id', $itemId)
                ->where(fn ($q) => $q->whereNull('l.expires_on')->orWhere('l.expires_on', '>=', $today))->sum('m.quantity_delta');
            $active = $item->low_stock_threshold !== null && (float) $qty <= (float) $item->low_stock_threshold;
            if (! $active) {
                if ($state->low_stock_active) DB::table('inventory_item_alert_states')->where('tenant_id', $tenantId)->where('item_id', $itemId)->update(['low_stock_active' => false]);
                return;
            }
            if (! $state->low_stock_active) {
                $revision = (int) $state->low_stock_revision + 1;
                DB::table('inventory_item_alert_states')->where('tenant_id', $tenantId)->where('item_id', $itemId)->update(['low_stock_active' => true, 'low_stock_revision' => $revision]);
                $this->inbox->recordOperational('inventory.low_stock', $itemId, "inventory.low_stock:$itemId:$revision", actorId: $actorId);
            }
        }, 3);
    }

    public function reconcileExpiring(?int $actorId = null, int $days = 30): int
    {
        $tenantId = $this->tenant->requireId();
        $today = Carbon::now('UTC')->toDateString();
        $through = Carbon::parse($today, 'UTC')->addDays($days)->toDateString();
        $ids = DB::table('inventory_lots as l')->where('l.tenant_id', $tenantId)
            ->where(function ($q) use ($today, $through) { $q->whereBetween('l.expires_on', [$today, $through])->orWhereIn('l.id', function ($sq) { $sq->select('lot_id')->from('inventory_lot_alert_states')->where('tenant_id', $this->tenant->requireId())->where('expiring_active', true); }); })
            ->orderBy('l.id')->pluck('l.id');
        $changed = 0;
        foreach ($ids as $id) $changed += (int) $this->reconcileLot((int) $id, $actorId, $today, $through);
        return $changed;
    }

    public function reconcileAllLowStock(?int $actorId = null): int
    {
        $count = 0;
        DB::table('inventory_items')->where('tenant_id', $this->tenant->requireId())->orderBy('id')
            ->chunkById(100, function ($items) use (&$count, $actorId) {
                foreach ($items as $item) {
                    $this->reconcileItem((int) $item->id, $actorId);
                    $count++;
                }
            });
        return $count;
    }

    public function reconcileLot(int $lotId, ?int $actorId = null, ?string $today = null, ?string $through = null): bool
    {
        $tenantId = $this->tenant->requireId();
        $today ??= Carbon::now('UTC')->toDateString();
        $through ??= Carbon::parse($today, 'UTC')->addDays(30)->toDateString();
        return DB::transaction(function () use ($tenantId, $lotId, $actorId, $today, $through) {
            $lot = DB::table('inventory_lots')->where('tenant_id', $tenantId)->where('id', $lotId)->first();
            if (! $lot) return false;
            DB::table('inventory_items')->where('tenant_id', $tenantId)->where('id', $lot->item_id)->lockForUpdate()->first();
            DB::table('inventory_lot_alert_states')->insertOrIgnore(['tenant_id' => $tenantId, 'item_id' => $lot->item_id, 'lot_id' => $lotId]);
            $state = DB::table('inventory_lot_alert_states')->where('tenant_id', $tenantId)->where('lot_id', $lotId)->lockForUpdate()->first();
            $quantity = DB::table('inventory_movements')->where('tenant_id', $tenantId)->where('lot_id', $lotId)->sum('quantity_delta');
            $active = $lot->expires_on !== null && $lot->expires_on >= $today && $lot->expires_on <= $through && (float) $quantity > 0;
            if (! $active) {
                if ($state->expiring_active) DB::table('inventory_lot_alert_states')->where('tenant_id', $tenantId)->where('lot_id', $lotId)->update(['expiring_active' => false]);
                return false;
            }
            if ($state->expiring_active) return false;
            $revision = (int) $state->expiring_revision + 1;
            DB::table('inventory_lot_alert_states')->where('tenant_id', $tenantId)->where('lot_id', $lotId)->update(['expiring_active' => true, 'expiring_revision' => $revision]);
            $this->inbox->recordOperational('inventory.lot_expiring', $lotId, "inventory.lot_expiring:$lotId:$revision", actorId: $actorId);
            return true;
        }, 3);
    }
}
