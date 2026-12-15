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
        Schema::create('patient_principals', function (Blueprint $table): void {
            $table->id();
            $table->char('email_lookup_hash', 64)->unique();
            $table->text('email_encrypted');
            $table->string('password');
            $table->string('status', 20)->default('active');
            $table->timestamp('email_verified_at', 6)->nullable();
            $table->timestamp('last_login_at', 6)->nullable();
            $table->timestamps();
            $table->index(['status', 'id']);
        });

        Schema::create('patient_principal_links', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained('patient')->restrictOnDelete();
            $table->foreignId('patient_principal_id')->constrained()->restrictOnDelete();
            $table->string('relationship_type', 20);
            $table->string('status', 20)->default('active');
            $table->string('verification_method', 30);
            $table->foreignId('verified_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('verified_at', 6);
            $table->string('authority_type', 30)->nullable();
            $table->string('authority_reference', 255)->nullable();
            $table->string('authority_verification_method', 30)->nullable();
            $table->foreignId('authority_verified_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('authority_verified_at', 6)->nullable();
            $table->timestamp('authority_expires_at', 6)->nullable();
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('revoked_at', 6)->nullable();
            $table->string('revocation_reason', 80)->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'patient_principal_id', 'status'], 'patient_link_principal_status_idx');
            $table->index(['tenant_id', 'patient_id', 'status'], 'patient_link_patient_status_idx');
        });

        Schema::create('patient_enrollment_challenges', function (Blueprint $table): void {
            $table->id();
            $table->char('token_hash', 64)->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained('patient')->restrictOnDelete();
            $table->foreignId('invited_by_user_id')->constrained('users')->restrictOnDelete();
            $table->string('relationship_type', 20);
            $table->char('email_lookup_hash', 64);
            $table->text('email_encrypted');
            $table->string('verification_method', 30);
            $table->string('authority_type', 30)->nullable();
            $table->string('authority_reference', 255)->nullable();
            $table->string('authority_verification_method', 30)->nullable();
            $table->foreignId('authority_verified_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('authority_verified_at', 6)->nullable();
            $table->timestamp('authority_expires_at', 6)->nullable();
            $table->timestamp('contact_verified_at', 6)->nullable();
            $table->timestamp('expires_at', 6);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('consumed_at', 6)->nullable();
            $table->timestamp('revoked_at', 6)->nullable();
            $table->timestamps();
            $table->index(['tenant_id', 'patient_id', 'expires_at'], 'patient_enrollment_expiry_idx');
        });

        Schema::create('patient_api_tokens', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('patient_principal_id')->constrained()->restrictOnDelete();
            $table->uuid('family_id');
            $table->char('token_hash', 64)->unique();
            $table->string('name', 80);
            $table->json('abilities');
            $table->timestamp('expires_at', 6);
            $table->timestamp('last_used_at', 6)->nullable();
            $table->timestamp('revoked_at', 6)->nullable();
            $table->unsignedBigInteger('replaced_by_id')->nullable();
            $table->timestamps();
            $table->foreign('replaced_by_id')->references('id')->on('patient_api_tokens')->nullOnDelete();
            $table->index(['patient_principal_id', 'revoked_at', 'expires_at'], 'patient_token_sessions_idx');
            $table->index(['family_id', 'revoked_at'], 'patient_token_family_idx');
        });

        Schema::create('patient_password_reset_tokens', function (Blueprint $table): void {
            $table->id();
            $table->char('email_lookup_hash', 64)->index();
            $table->char('token_hash', 64)->unique();
            $table->timestamp('expires_at', 6);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('consumed_at', 6)->nullable();
            $table->timestamp('revoked_at', 6)->nullable();
            $table->timestamp('created_at', 6);
        });

        Schema::create('patient_auth_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('patient_principal_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('tenant_id')->nullable()->constrained()->nullOnDelete();
            $table->string('action', 50);
            $table->string('outcome', 30);
            $table->char('identifier_hash', 64)->nullable();
            $table->string('request_id', 100)->nullable();
            $table->ipAddress('ip_address')->nullable();
            $table->string('user_agent', 512)->nullable();
            $table->timestamp('occurred_at', 6);
            $table->json('metadata')->nullable();
            $table->index(['patient_principal_id', 'occurred_at'], 'patient_auth_principal_event_idx');
            $table->index(['tenant_id', 'occurred_at'], 'patient_auth_tenant_event_idx');
            $table->index(['action', 'occurred_at'], 'patient_auth_action_event_idx');
        });

        MigrationGuard::create(
            'patient_link_insert_guard', 'patient_principal_links', 'insert',
            'NOT EXISTS (SELECT 1 FROM patient WHERE id = NEW.patient_id AND tenant_id = NEW.tenant_id) OR '
            .'NEW.verified_by_user_id IS NULL OR NEW.verified_at IS NULL OR '
            .'NOT EXISTS (SELECT 1 FROM tenant_user WHERE user_id = NEW.verified_by_user_id AND tenant_id = NEW.tenant_id) OR '
            .'(NEW.authority_verified_by_user_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM tenant_user WHERE user_id = NEW.authority_verified_by_user_id AND tenant_id = NEW.tenant_id)) OR '
            .'(NEW.relationship_type = \'guardian\' AND (NEW.authority_type IS NULL OR NEW.authority_reference IS NULL OR NEW.authority_verification_method IS NULL OR NEW.authority_verified_by_user_id IS NULL OR NEW.authority_verified_at IS NULL)) OR '
            .'(NEW.revoked_by_user_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM tenant_user WHERE user_id = NEW.revoked_by_user_id AND tenant_id = NEW.tenant_id)) OR '
            .'NEW.relationship_type NOT IN (\'self\', \'guardian\') OR NEW.status NOT IN (\'active\', \'suspended\', \'revoked\', \'expired\')',
            'Patient access link violates clinic or relationship integrity'
        );
        MigrationGuard::create(
            'patient_link_update_guard', 'patient_principal_links', 'update',
            'NEW.tenant_id <> OLD.tenant_id OR NEW.patient_id <> OLD.patient_id OR NEW.patient_principal_id <> OLD.patient_principal_id OR NEW.relationship_type <> OLD.relationship_type OR '
            .'NOT EXISTS (SELECT 1 FROM patient WHERE id = NEW.patient_id AND tenant_id = NEW.tenant_id) OR '
            .'NEW.status NOT IN (\'active\', \'suspended\', \'revoked\', \'expired\') OR '
            .'NEW.verification_method <> OLD.verification_method OR NEW.verified_by_user_id <> OLD.verified_by_user_id OR NEW.verified_at <> OLD.verified_at OR '
            .'(NEW.authority_type <> OLD.authority_type OR (NEW.authority_type IS NULL AND OLD.authority_type IS NOT NULL) OR (NEW.authority_type IS NOT NULL AND OLD.authority_type IS NULL)) OR '
            .'(NEW.authority_reference <> OLD.authority_reference OR (NEW.authority_reference IS NULL AND OLD.authority_reference IS NOT NULL) OR (NEW.authority_reference IS NOT NULL AND OLD.authority_reference IS NULL)) OR '
            .'(NEW.authority_verification_method <> OLD.authority_verification_method OR (NEW.authority_verification_method IS NULL AND OLD.authority_verification_method IS NOT NULL) OR (NEW.authority_verification_method IS NOT NULL AND OLD.authority_verification_method IS NULL)) OR '
            .'(NEW.authority_verified_by_user_id <> OLD.authority_verified_by_user_id OR (NEW.authority_verified_by_user_id IS NULL AND OLD.authority_verified_by_user_id IS NOT NULL) OR (NEW.authority_verified_by_user_id IS NOT NULL AND OLD.authority_verified_by_user_id IS NULL)) OR '
            .'(NEW.authority_verified_at <> OLD.authority_verified_at OR (NEW.authority_verified_at IS NULL AND OLD.authority_verified_at IS NOT NULL) OR (NEW.authority_verified_at IS NOT NULL AND OLD.authority_verified_at IS NULL)) OR '
            .'(NEW.authority_expires_at <> OLD.authority_expires_at OR (NEW.authority_expires_at IS NULL AND OLD.authority_expires_at IS NOT NULL) OR (NEW.authority_expires_at IS NOT NULL AND OLD.authority_expires_at IS NULL)) OR '
            .'(NEW.status = \'revoked\' AND (NEW.revoked_at IS NULL OR NEW.revoked_by_user_id IS NULL)) OR '
            .'(OLD.revoked_at IS NOT NULL AND (NEW.status <> \'revoked\' OR NEW.revoked_at <> OLD.revoked_at OR NEW.revoked_by_user_id <> OLD.revoked_by_user_id OR NEW.revocation_reason <> OLD.revocation_reason)) OR '
            .'(NEW.revoked_by_user_id IS NOT NULL AND (OLD.revoked_by_user_id IS NULL OR NEW.revoked_by_user_id <> OLD.revoked_by_user_id) AND NOT EXISTS (SELECT 1 FROM tenant_user WHERE user_id = NEW.revoked_by_user_id AND tenant_id = NEW.tenant_id))',
            'Patient access link identity is immutable and clinic scoped'
        );
        MigrationGuard::create('patient_link_delete_guard', 'patient_principal_links', 'delete', '1 = 1', 'Patient access links are retained for audit');

        MigrationGuard::create(
            'patient_enrollment_insert_guard', 'patient_enrollment_challenges', 'insert',
            'NOT EXISTS (SELECT 1 FROM patient WHERE id = NEW.patient_id AND tenant_id = NEW.tenant_id) OR '
            .'NOT EXISTS (SELECT 1 FROM tenant_user WHERE user_id = NEW.invited_by_user_id AND tenant_id = NEW.tenant_id) OR '
            .'NEW.relationship_type NOT IN (\'self\', \'guardian\') OR '
            .'(NEW.relationship_type = \'guardian\' AND (NEW.authority_type IS NULL OR NEW.authority_reference IS NULL OR NEW.authority_verification_method IS NULL OR NEW.authority_verified_by_user_id IS NULL OR NEW.authority_verified_at IS NULL)) OR '
            .'(NEW.authority_verified_by_user_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM tenant_user WHERE user_id = NEW.authority_verified_by_user_id AND tenant_id = NEW.tenant_id))',
            'Patient enrollment challenge violates clinic or authority requirements'
        );
        MigrationGuard::create(
            'patient_enrollment_update_guard', 'patient_enrollment_challenges', 'update',
            'NEW.tenant_id <> OLD.tenant_id OR NEW.patient_id <> OLD.patient_id OR NEW.invited_by_user_id <> OLD.invited_by_user_id OR NEW.relationship_type <> OLD.relationship_type OR NEW.email_lookup_hash <> OLD.email_lookup_hash OR NEW.token_hash <> OLD.token_hash',
            'Patient enrollment challenge identity is immutable'
        );
        MigrationGuard::create('patient_enrollment_delete_guard', 'patient_enrollment_challenges', 'delete', '1 = 1', 'Patient enrollment evidence is retained');

        foreach (['patient_auth_events_update_guard' => 'update', 'patient_auth_events_delete_guard' => 'delete'] as $guard => $event) {
            MigrationGuard::create($guard, 'patient_auth_events', $event, '1 = 1', 'Patient authentication audit is append-only');
        }
        MigrationGuard::create('patient_reset_delete_guard', 'patient_password_reset_tokens', 'delete', '1 = 1', 'Patient reset evidence is retained');
    }

    public function down(): void
    {
        foreach (['patient_principal_links', 'patient_enrollment_challenges', 'patient_api_tokens', 'patient_password_reset_tokens', 'patient_auth_events', 'patient_principals'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Retain patient identity and authentication evidence; rollback requires an explicit retention plan.');
            }
        }

        MigrationGuard::drop('patient_link_insert_guard', 'patient_principal_links');
        MigrationGuard::drop('patient_link_update_guard', 'patient_principal_links');
        MigrationGuard::drop('patient_link_delete_guard', 'patient_principal_links');
        MigrationGuard::drop('patient_enrollment_insert_guard', 'patient_enrollment_challenges');
        MigrationGuard::drop('patient_enrollment_update_guard', 'patient_enrollment_challenges');
        MigrationGuard::drop('patient_enrollment_delete_guard', 'patient_enrollment_challenges');
        MigrationGuard::drop('patient_auth_events_update_guard', 'patient_auth_events');
        MigrationGuard::drop('patient_auth_events_delete_guard', 'patient_auth_events');
        MigrationGuard::drop('patient_reset_delete_guard', 'patient_password_reset_tokens');

        Schema::dropIfExists('patient_auth_events');
        Schema::dropIfExists('patient_password_reset_tokens');
        Schema::dropIfExists('patient_api_tokens');
        Schema::dropIfExists('patient_enrollment_challenges');
        Schema::dropIfExists('patient_principal_links');
        Schema::dropIfExists('patient_principals');
    }
};
