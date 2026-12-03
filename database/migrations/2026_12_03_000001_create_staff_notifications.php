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
        Schema::create('staff_notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('recipient_user_id')->constrained('users')->restrictOnDelete();
            // Retain the typed source and deduplication key after an appointment is deleted.
            $table->unsignedBigInteger('appointment_id');
            $table->unsignedBigInteger('patient_id');
            $table->string('type', 40);
            $table->string('event_key', 100);
            $table->timestamp('created_at');
            $table->timestamp('read_at')->nullable();
            $table->unique(['tenant_id', 'recipient_user_id', 'appointment_id', 'type', 'event_key'], 'staff_notifications_occurrence_unique');
            $table->index(['tenant_id', 'recipient_user_id', 'created_at', 'id'], 'staff_notifications_inbox_index');
            $table->index(['tenant_id', 'recipient_user_id', 'read_at', 'created_at', 'id'], 'staff_notifications_unread_index');
            $table->index('recipient_user_id');
        });

        $lock = DB::getDriverName() === 'pgsql' ? ' FOR SHARE' : '';
        MigrationGuard::create('staff_notifications_insert_guard', 'staff_notifications', 'insert',
            "NEW.type <> 'appointment.activity' OR NEW.event_key = '' OR NEW.read_at IS NOT NULL"
            ." OR NOT EXISTS (SELECT 1 FROM tenants WHERE id = NEW.tenant_id AND active = TRUE$lock)"
            ." OR NOT EXISTS (SELECT 1 FROM appointment WHERE id = NEW.appointment_id AND tenant_id = NEW.tenant_id AND patient_id = NEW.patient_id$lock)"
            ." OR NOT EXISTS (SELECT 1 FROM tenant_user WHERE tenant_id = NEW.tenant_id AND user_id = NEW.recipient_user_id$lock)",
            'Invalid staff notification source or recipient');

        MigrationGuard::create('staff_notifications_update_guard', 'staff_notifications', 'update',
            'NEW.id <> OLD.id OR NEW.tenant_id <> OLD.tenant_id OR NEW.recipient_user_id <> OLD.recipient_user_id'
            .' OR NEW.appointment_id <> OLD.appointment_id OR NEW.patient_id <> OLD.patient_id'
            .' OR NEW.type <> OLD.type OR NEW.event_key <> OLD.event_key OR NEW.created_at <> OLD.created_at'
            .' OR (OLD.read_at IS NOT NULL AND (NEW.read_at IS NULL OR NEW.read_at <> OLD.read_at))'
            .' OR (NEW.read_at IS NOT NULL AND NEW.read_at < OLD.created_at)',
            'Staff notification ownership, occurrence and first-read time are immutable');
    }

    public function down(): void
    {
        MigrationGuard::drop('staff_notifications_update_guard', 'staff_notifications');
        MigrationGuard::drop('staff_notifications_insert_guard', 'staff_notifications');
        Schema::dropIfExists('staff_notifications');
    }
};
