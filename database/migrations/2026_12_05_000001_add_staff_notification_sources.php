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
        Schema::table('tasks', function (Blueprint $table) {
            $table->unsignedBigInteger('staff_notification_revision')->default(0);
            $table->unsignedBigInteger('staff_assignment_revision')->default(0);
        });

        DB::statement('ALTER TABLE staff_notifications ALTER COLUMN appointment_id DROP NOT NULL, ALTER COLUMN patient_id DROP NOT NULL');
        Schema::table('staff_notifications', function (Blueprint $table) {
            $table->unsignedBigInteger('task_id')->nullable();
            $table->unsignedBigInteger('task_assignment_revision')->nullable();
            $table->unsignedBigInteger('conversation_thread_id')->nullable();
            $table->unsignedBigInteger('conversation_message_id')->nullable();
            $table->unique(['tenant_id', 'recipient_user_id', 'task_id', 'type', 'event_key'], 'staff_notifications_task_occurrence_unique');
            $table->unique(['tenant_id', 'recipient_user_id', 'conversation_message_id'], 'staff_notifications_message_occurrence_unique');
        });

        $this->installGuards(includeM2: true);
    }

    public function down(): void
    {
        if (DB::table('staff_notifications')->where('type', '<>', 'appointment.activity')->exists()) {
            throw new RuntimeException('Preserve staff notification history before rolling back its source types.');
        }

        $this->installGuards(includeM2: false);
        DB::statement('ALTER TABLE staff_notifications ALTER COLUMN appointment_id SET NOT NULL, ALTER COLUMN patient_id SET NOT NULL');
        Schema::table('staff_notifications', function (Blueprint $table) {
            $table->dropUnique('staff_notifications_task_occurrence_unique');
            $table->dropUnique('staff_notifications_message_occurrence_unique');
            $table->dropColumn(['task_id', 'task_assignment_revision', 'conversation_thread_id', 'conversation_message_id']);
        });
        Schema::table('tasks', function (Blueprint $table) {
            $table->dropColumn(['staff_notification_revision', 'staff_assignment_revision']);
        });
    }

    private function installGuards(bool $includeM2): void
    {
        MigrationGuard::drop('staff_notifications_update_guard', 'staff_notifications');
        MigrationGuard::drop('staff_notifications_insert_guard', 'staff_notifications');
        $appointment = 'EXISTS (SELECT 1 FROM appointment WHERE id = NEW.appointment_id AND tenant_id = NEW.tenant_id AND patient_id = NEW.patient_id FOR SHARE)';
        $source = "NEW.type = 'appointment.activity' AND $appointment";
        $immutable = ['id', 'tenant_id', 'recipient_user_id', 'appointment_id', 'patient_id', 'type', 'event_key', 'created_at'];
        if ($includeM2) {
            $source = <<<SQL
                CASE
                    WHEN NEW.type = 'appointment.activity' THEN
                        NEW.task_id IS NULL AND NEW.task_assignment_revision IS NULL
                        AND NEW.conversation_thread_id IS NULL AND NEW.conversation_message_id IS NULL AND $appointment
                    WHEN NEW.type = 'message.received' THEN
                        NEW.appointment_id IS NULL AND NEW.patient_id IS NULL AND NEW.task_id IS NULL AND NEW.task_assignment_revision IS NULL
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
                        NEW.appointment_id IS NULL AND NEW.conversation_thread_id IS NULL AND NEW.conversation_message_id IS NULL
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
