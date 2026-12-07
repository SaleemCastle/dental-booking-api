<?php

use App\Support\MigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->decimal('low_stock_threshold', 18, 6)->nullable();
        });
        Schema::table('procurement_suppliers', function (Blueprint $table) { $table->unsignedBigInteger('notification_revision')->default(0); });
        DB::statement('ALTER TABLE inventory_items ADD CONSTRAINT inventory_item_low_stock_threshold_check CHECK (low_stock_threshold IS NULL OR (low_stock_threshold >= 0 AND low_stock_threshold <= 999999999999.999999))');

        Schema::create('inventory_item_alert_states', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('item_id');
            $table->boolean('low_stock_active')->default(false);
            $table->unsignedBigInteger('low_stock_revision')->default(0);
            $table->primary(['tenant_id', 'item_id']);
            $table->foreign(['tenant_id', 'item_id'])->references(['tenant_id', 'id'])->on('inventory_items')->restrictOnDelete();
        });
        Schema::create('inventory_lot_alert_states', function (Blueprint $table) {
            $table->unsignedBigInteger('tenant_id');
            $table->unsignedBigInteger('item_id');
            $table->unsignedBigInteger('lot_id');
            $table->boolean('expiring_active')->default(false);
            $table->unsignedBigInteger('expiring_revision')->default(0);
            $table->primary(['tenant_id', 'lot_id']);
            $table->foreign(['tenant_id', 'item_id', 'lot_id'])->references(['tenant_id', 'item_id', 'id'])->on('inventory_lots')->restrictOnDelete();
        });

        DB::statement('ALTER TABLE staff_notifications ALTER COLUMN type TYPE varchar(64)');
        Schema::table('staff_notifications', function (Blueprint $table) {
            $table->string('source_kind', 40)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->unique(['tenant_id', 'recipient_user_id', 'source_kind', 'source_id', 'type', 'event_key'], 'staff_notifications_operational_occurrence_unique');
            $table->index(['tenant_id', 'source_kind', 'source_id'], 'staff_notifications_operational_source_index');
        });
        DB::statement('ALTER TABLE staff_notifications ADD CONSTRAINT staff_notification_source_pair_check CHECK ((source_kind IS NULL) = (source_id IS NULL))');

        $this->installGuards(true);
    }

    public function down(): void
    {
        if (DB::table('staff_notifications')->whereNotNull('source_kind')->exists()
            || DB::table('inventory_item_alert_states')->exists()
            || DB::table('inventory_lot_alert_states')->exists()) {
            throw new RuntimeException('Preserve operational notification history and alert state; use a forward migration.');
        }

        $this->installGuards(false);
        DB::statement('ALTER TABLE staff_notifications DROP CONSTRAINT staff_notification_source_pair_check');
        Schema::table('staff_notifications', function (Blueprint $table) {
            $table->dropUnique('staff_notifications_operational_occurrence_unique');
            $table->dropIndex('staff_notifications_operational_source_index');
            $table->dropColumn(['source_kind', 'source_id']);
        });
        DB::statement('ALTER TABLE staff_notifications ALTER COLUMN type TYPE varchar(40)');
        Schema::drop('inventory_lot_alert_states');
        Schema::drop('inventory_item_alert_states');
        DB::statement('ALTER TABLE inventory_items DROP CONSTRAINT inventory_item_low_stock_threshold_check');
        Schema::table('inventory_items', function (Blueprint $table) {
            $table->dropColumn('low_stock_threshold');
        });
        Schema::table('procurement_suppliers', function (Blueprint $table) { $table->dropColumn('notification_revision'); });
    }

    private function installGuards(bool $includeOperational): void
    {
        MigrationGuard::drop('staff_notifications_update_guard', 'staff_notifications');
        MigrationGuard::drop('staff_notifications_insert_guard', 'staff_notifications');
        $appointment = 'EXISTS (SELECT 1 FROM appointment WHERE id = NEW.appointment_id AND tenant_id = NEW.tenant_id AND patient_id = NEW.patient_id FOR SHARE)';
        $source = "NEW.type = 'appointment.activity' AND $appointment";
        $immutable = ['id', 'tenant_id', 'recipient_user_id', 'appointment_id', 'patient_id', 'type', 'event_key', 'created_at'];
        if ($includeOperational) {
            $operational = <<<SQL
                CASE NEW.source_kind
                    WHEN 'inventory_item' THEN
                        NEW.type = 'inventory.low_stock' AND NEW.patient_id IS NULL AND
                        EXISTS (SELECT 1 FROM inventory_items WHERE tenant_id = NEW.tenant_id AND id = NEW.source_id FOR SHARE)
                    WHEN 'inventory_lot' THEN
                        NEW.type = 'inventory.lot_expiring' AND NEW.patient_id IS NULL AND
                        EXISTS (SELECT 1 FROM inventory_lots WHERE tenant_id = NEW.tenant_id AND id = NEW.source_id FOR SHARE)
                    WHEN 'supplier' THEN
                        NEW.type IN ('procurement.supplier_created', 'procurement.supplier_status_changed') AND NEW.patient_id IS NULL AND
                        EXISTS (SELECT 1 FROM procurement_suppliers WHERE tenant_id = NEW.tenant_id AND id = NEW.source_id FOR SHARE)
                    WHEN 'purchase_order' THEN
                        NEW.type IN ('procurement.purchase_order_created', 'procurement.purchase_order_replaced') AND NEW.patient_id IS NULL AND
                        EXISTS (SELECT 1 FROM procurement_orders WHERE tenant_id = NEW.tenant_id AND id = NEW.source_id FOR SHARE)
                    WHEN 'supplier_receipt' THEN
                        NEW.type = 'procurement.supplier_receipt_recorded' AND NEW.patient_id IS NULL AND
                        EXISTS (SELECT 1 FROM procurement_supplier_receipts WHERE tenant_id = NEW.tenant_id AND id = NEW.source_id FOR SHARE)
                    WHEN 'supplier_invoice' THEN
                        NEW.type = 'procurement.supplier_invoice_recorded' AND NEW.patient_id IS NULL AND
                        EXISTS (SELECT 1 FROM procurement_supplier_invoices WHERE tenant_id = NEW.tenant_id AND id = NEW.source_id FOR SHARE)
                    WHEN 'insurance_prior_authorization' THEN
                        NEW.type = 'insurance.prior_authorization_status_changed' AND
                        EXISTS (SELECT 1 FROM insurance_prior_authorizations WHERE tenant_id = NEW.tenant_id AND id = NEW.source_id AND patient_id = NEW.patient_id FOR SHARE)
                    WHEN 'insurance_claim' THEN
                        NEW.type = 'insurance.claim_status_changed' AND
                        EXISTS (SELECT 1 FROM insurance_claims WHERE tenant_id = NEW.tenant_id AND id = NEW.source_id AND patient_id = NEW.patient_id FOR SHARE)
                    ELSE FALSE
                END
                SQL;
            $source = <<<SQL
                CASE
                    WHEN NEW.source_kind IS NOT NULL THEN
                        NEW.appointment_id IS NULL AND NEW.task_id IS NULL AND NEW.task_assignment_revision IS NULL
                        AND NEW.conversation_thread_id IS NULL AND NEW.conversation_message_id IS NULL
                        AND ($operational)
                    WHEN NEW.type = 'appointment.activity' THEN
                        NEW.source_kind IS NULL AND NEW.source_id IS NULL
                        AND NEW.task_id IS NULL AND NEW.task_assignment_revision IS NULL
                        AND NEW.conversation_thread_id IS NULL AND NEW.conversation_message_id IS NULL AND $appointment
                    WHEN NEW.type = 'message.received' THEN
                        NEW.source_kind IS NULL AND NEW.source_id IS NULL
                        AND NEW.appointment_id IS NULL AND NEW.patient_id IS NULL AND NEW.task_id IS NULL AND NEW.task_assignment_revision IS NULL
                        AND EXISTS (
                            SELECT 1 FROM conversation_messages m
                            JOIN conversation_threads t ON t.id = m.thread_id AND t.tenant_id = m.tenant_id
                            JOIN conversation_participants p ON p.thread_id = t.id AND p.tenant_id = t.tenant_id
                            WHERE m.id = NEW.conversation_message_id AND m.tenant_id = NEW.tenant_id
                              AND m.kind = 'message' AND m.actor_id <> NEW.recipient_user_id
                              AND t.id = NEW.conversation_thread_id AND t.patient_id IS NULL
                              AND p.user_id = NEW.recipient_user_id
                              AND m.recipient_ids::jsonb @> jsonb_build_array(p.id)
                              AND NOT EXISTS (SELECT 1 FROM conversation_access_states s
                                  WHERE s.participant_id = p.id AND s.tenant_id = p.tenant_id AND NOT s.active)
                              AND NEW.event_key = 'message:' || m.id::text
                        )
                    WHEN NEW.type IN ('task.assigned', 'task.reassigned', 'task.due_date_changed') THEN
                        NEW.source_kind IS NULL AND NEW.source_id IS NULL
                        AND NEW.appointment_id IS NULL AND NEW.conversation_thread_id IS NULL AND NEW.conversation_message_id IS NULL
                        AND EXISTS (
                            SELECT 1 FROM tasks WHERE id = NEW.task_id AND tenant_id = NEW.tenant_id
                              AND assignee_id = NEW.recipient_user_id AND patient_id IS NOT DISTINCT FROM NEW.patient_id
                              AND status IN ('pending', 'in_progress')
                              AND staff_assignment_revision = NEW.task_assignment_revision
                              AND staff_notification_revision > 0
                              AND NEW.event_key = 'task:' || staff_notification_revision::text FOR SHARE
                        )
                    ELSE FALSE
                END
                SQL;
            $immutable = [...$immutable, 'task_id', 'task_assignment_revision', 'conversation_thread_id', 'conversation_message_id', 'source_kind', 'source_id'];
        } else {
            $source = "NEW.source_kind IS NULL AND NEW.source_id IS NULL AND NEW.type = 'appointment.activity' AND $appointment";
            $immutable = [...$immutable, 'task_id', 'task_assignment_revision', 'conversation_thread_id', 'conversation_message_id'];
        }

        MigrationGuard::create('staff_notifications_insert_guard', 'staff_notifications', 'insert',
            "NEW.event_key = '' OR NEW.read_at IS NOT NULL"
            .' OR NOT EXISTS (SELECT 1 FROM tenants WHERE id = NEW.tenant_id AND active = TRUE)'
            .' OR NOT EXISTS (SELECT 1 FROM tenant_user WHERE tenant_id = NEW.tenant_id AND user_id = NEW.recipient_user_id FOR SHARE)'
            ." OR NOT ($source)", 'Invalid staff notification source or recipient');
        $immutableChecks = array_map(fn (string $column) => "NEW.$column IS DISTINCT FROM OLD.$column", $immutable);
        MigrationGuard::create('staff_notifications_update_guard', 'staff_notifications', 'update',
            implode(' OR ', $immutableChecks)
            .' OR (OLD.read_at IS NOT NULL AND NEW.read_at IS DISTINCT FROM OLD.read_at)'
            .' OR (NEW.read_at IS NOT NULL AND NEW.read_at < OLD.created_at)',
            'Staff notification ownership, occurrence and first-read time are immutable');
    }
};
