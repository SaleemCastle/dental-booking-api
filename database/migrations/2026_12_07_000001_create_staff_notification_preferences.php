<?php

use App\Support\MigrationGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_notification_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('recipient_user_id')->constrained('users')->restrictOnDelete();
            $table->string('type', 64);
            $table->string('channel', 20);
            $table->boolean('enabled')->default(true);
            $table->timestamps();
            $table->unique(['tenant_id', 'recipient_user_id', 'type', 'channel'], 'staff_notification_preference_unique');
        });

        MigrationGuard::create('staff_notification_preferences_insert_guard', 'staff_notification_preferences', 'insert',
            "NEW.channel <> 'in_app' OR NEW.type NOT IN ('appointment.activity','message.received','task.assigned','task.reassigned','task.due_date_changed','inventory.low_stock','inventory.lot_expiring','procurement.supplier_created','procurement.supplier_status_changed','procurement.purchase_order_created','procurement.purchase_order_replaced','procurement.supplier_receipt_recorded','procurement.supplier_invoice_recorded','insurance.prior_authorization_status_changed','insurance.claim_status_changed')"
            .' OR NOT EXISTS (SELECT 1 FROM tenants WHERE id = NEW.tenant_id AND active = TRUE)'
            .' OR NOT EXISTS (SELECT 1 FROM tenant_user WHERE tenant_id = NEW.tenant_id AND user_id = NEW.recipient_user_id)',
            'Invalid staff notification preference');
        MigrationGuard::create('staff_notification_preferences_update_guard', 'staff_notification_preferences', 'update',
            'NEW.id <> OLD.id OR NEW.tenant_id <> OLD.tenant_id OR NEW.recipient_user_id <> OLD.recipient_user_id'
            .' OR NEW.type <> OLD.type OR NEW.channel <> OLD.channel',
            'Staff notification preference ownership is immutable');
    }

    public function down(): void
    {
        MigrationGuard::drop('staff_notification_preferences_update_guard', 'staff_notification_preferences');
        MigrationGuard::drop('staff_notification_preferences_insert_guard', 'staff_notification_preferences');
        Schema::dropIfExists('staff_notification_preferences');
    }
};
