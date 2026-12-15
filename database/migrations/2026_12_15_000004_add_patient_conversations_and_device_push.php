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
        Schema::table('conversation_messages', function (Blueprint $table): void {
            $table->foreignId('sender_principal_id')->nullable()->after('actor_id')->constrained('patient_principals')->restrictOnDelete();
            $table->foreignId('sender_principal_link_id')->nullable()->after('sender_principal_id')->constrained('patient_principal_links')->restrictOnDelete();
            $table->index(['tenant_id', 'sender_principal_id', 'created_at'], 'conversation_patient_sender_idx');
            $table->unique(['tenant_id', 'sender_principal_id', 'idempotency_key'], 'conversation_patient_send_unique');
        });
        Schema::table('conversation_messages', function (Blueprint $table): void {
            $table->unsignedBigInteger('actor_id')->nullable()->change();
        });

        MigrationGuard::drop('conversation_messages_insert', 'conversation_messages');
        $staffSender = "NEW.actor_id IS NOT NULL AND NEW.sender_principal_id IS NULL AND NEW.sender_principal_link_id IS NULL AND EXISTS (SELECT 1 FROM conversation_participants WHERE tenant_id = NEW.tenant_id AND thread_id = NEW.thread_id AND id = NEW.sender_id AND user_id = NEW.actor_id)";
        $patientSender = "NEW.actor_id IS NULL AND NEW.sender_principal_id IS NOT NULL AND NEW.sender_principal_link_id IS NOT NULL AND EXISTS (SELECT 1 FROM conversation_participants participant JOIN conversation_threads thread ON thread.tenant_id = participant.tenant_id AND thread.id = participant.thread_id JOIN patient patient_record ON patient_record.tenant_id = thread.tenant_id AND patient_record.id = thread.patient_id JOIN tenants tenant ON tenant.id = thread.tenant_id JOIN patient_principal_links link ON link.id = NEW.sender_principal_link_id AND link.tenant_id = thread.tenant_id AND link.patient_id = thread.patient_id AND link.patient_principal_id = NEW.sender_principal_id WHERE participant.tenant_id = NEW.tenant_id AND participant.thread_id = NEW.thread_id AND participant.id = NEW.sender_id AND participant.patient_id = thread.patient_id AND thread.patient_id IS NOT NULL AND patient_record.archived_at IS NULL AND tenant.active = TRUE AND link.status = 'active' AND (link.authority_expires_at IS NULL OR link.authority_expires_at > CURRENT_TIMESTAMP) AND (link.relationship_type = 'self' OR (link.relationship_type = 'guardian' AND link.authority_verified_at IS NOT NULL AND link.authority_type IS NOT NULL)))";
        MigrationGuard::create('conversation_messages_insert', 'conversation_messages', 'insert', "NOT (($staffSender) OR ($patientSender)) OR (NEW.supersedes_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM conversation_messages WHERE tenant_id = NEW.tenant_id AND thread_id = NEW.thread_id AND id = NEW.supersedes_id))", 'Invalid conversation sender or patient relationship');

        Schema::create('patient_devices', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('patient_principal_id')->constrained('patient_principals')->restrictOnDelete();
            $table->text('token_encrypted');
            $table->string('token_hash', 64)->unique();
            $table->string('platform', 12);
            $table->string('status', 12)->default('active');
            $table->timestampTz('last_registered_at');
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
            $table->index(['patient_principal_id', 'status'], 'patient_devices_principal_status_idx');
        });

        Schema::create('patient_device_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_device_id')->constrained('patient_devices')->cascadeOnDelete();
            $table->foreignId('patient_principal_link_id')->constrained('patient_principal_links')->restrictOnDelete();
            $table->string('event_key', 64);
            $table->string('opt_in_version', 64)->nullable();
            $table->timestampTz('opted_in_at')->nullable();
            $table->timestampTz('revoked_at')->nullable();
            $table->timestampsTz();
            $table->unique(['patient_device_id', 'patient_principal_link_id', 'event_key'], 'patient_device_subscription_unique');
            $table->index(['tenant_id', 'event_key', 'revoked_at'], 'patient_device_subscription_dispatch_idx');
        });

        $subscriptionInvalid = "NEW.event_key <> 'conversation.message_received' OR NOT EXISTS (SELECT 1 FROM patient_devices device WHERE device.id = NEW.patient_device_id AND device.patient_principal_id = (SELECT patient_principal_id FROM patient_principal_links WHERE id = NEW.patient_principal_link_id)) OR NOT EXISTS (SELECT 1 FROM patient_principal_links link JOIN patient patient_record ON patient_record.tenant_id = link.tenant_id AND patient_record.id = link.patient_id JOIN tenants tenant ON tenant.id = link.tenant_id WHERE link.id = NEW.patient_principal_link_id AND link.tenant_id = NEW.tenant_id AND link.status = 'active' AND patient_record.archived_at IS NULL AND tenant.active = TRUE AND (link.authority_expires_at IS NULL OR link.authority_expires_at > CURRENT_TIMESTAMP) AND (link.relationship_type = 'self' OR (link.relationship_type = 'guardian' AND link.authority_verified_at IS NOT NULL AND link.authority_type IS NOT NULL)))";
        MigrationGuard::create('patient_device_subscription_insert', 'patient_device_subscriptions', 'insert', "NEW.revoked_at IS NULL AND ($subscriptionInvalid)", 'Invalid patient device opt-in relationship');
        MigrationGuard::create('patient_device_subscription_update', 'patient_device_subscriptions', 'update', "NEW.revoked_at IS NULL AND ($subscriptionInvalid)", 'Invalid patient device opt-in relationship');
    }

    public function down(): void
    {
        if (DB::table('conversation_messages')->whereNotNull('sender_principal_id')->exists()
            || DB::table('patient_devices')->exists()) {
            throw new RuntimeException('Export and securely revoke patient conversation and device records before rollback.');
        }
        MigrationGuard::drop('patient_device_subscription_insert', 'patient_device_subscriptions');
        MigrationGuard::drop('patient_device_subscription_update', 'patient_device_subscriptions');
        Schema::dropIfExists('patient_device_subscriptions');
        Schema::dropIfExists('patient_devices');

        MigrationGuard::drop('conversation_messages_insert', 'conversation_messages');
        Schema::table('conversation_messages', function (Blueprint $table): void {
            $table->dropUnique('conversation_patient_send_unique');
            $table->dropIndex('conversation_patient_sender_idx');
            $table->dropForeign(['sender_principal_id']);
            $table->dropForeign(['sender_principal_link_id']);
            $table->dropColumn(['sender_principal_id', 'sender_principal_link_id']);
        });
        Schema::table('conversation_messages', function (Blueprint $table): void {
            $table->unsignedBigInteger('actor_id')->nullable(false)->change();
        });
        $original = "NOT EXISTS (SELECT 1 FROM conversation_participants WHERE tenant_id = NEW.tenant_id AND thread_id = NEW.thread_id AND id = NEW.sender_id AND user_id = NEW.actor_id) OR (NEW.supersedes_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM conversation_messages WHERE tenant_id = NEW.tenant_id AND thread_id = NEW.thread_id AND id = NEW.supersedes_id))";
        MigrationGuard::create('conversation_messages_insert', 'conversation_messages', 'insert', $original, 'Invalid messaging clinic relationship');
    }
};
