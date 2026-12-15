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
        Schema::create('patient_treatment_plan_publications', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('treatment_plan_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('version');
            $table->longText('snapshot');
            $table->foreignId('published_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('published_at', 6);
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('revoked_at', 6)->nullable();
            $table->unique(['tenant_id', 'treatment_plan_id', 'version'], 'patient_plan_publication_version_unique');
            $table->index(['tenant_id', 'treatment_plan_id', 'revoked_at', 'id'], 'patient_plan_publication_current_idx');
        });
        MigrationGuard::create('patient_plan_publication_insert_guard', 'patient_treatment_plan_publications', 'insert', implode(' OR ', [
            'NEW.version < 1', 'NEW.snapshot IS NULL', 'NEW.revoked_at IS NOT NULL OR NEW.revoked_by_user_id IS NOT NULL',
            'NOT EXISTS (SELECT 1 FROM treatment_plans p WHERE p.id=NEW.treatment_plan_id AND p.tenant_id=NEW.tenant_id AND p.status IN (\'active\',\'completed\'))',
            'NOT EXISTS (SELECT 1 FROM tenant_user tu WHERE tu.user_id=NEW.published_by_user_id AND tu.tenant_id=NEW.tenant_id)',
            'EXISTS (SELECT 1 FROM patient_treatment_plan_publications active WHERE active.tenant_id=NEW.tenant_id AND active.treatment_plan_id=NEW.treatment_plan_id AND active.revoked_at IS NULL)',
        ]), 'Patient plan publication requires an active clinic plan and actor');
        MigrationGuard::create('patient_plan_publication_update_guard', 'patient_treatment_plan_publications', 'update', implode(' OR ', [
            'NEW.tenant_id <> OLD.tenant_id', 'NEW.public_id <> OLD.public_id', 'NEW.treatment_plan_id <> OLD.treatment_plan_id',
            'NEW.version <> OLD.version', 'NEW.snapshot <> OLD.snapshot', 'NEW.published_by_user_id <> OLD.published_by_user_id',
            'NEW.published_at <> OLD.published_at', '(OLD.revoked_at IS NOT NULL AND (NEW.revoked_at <> OLD.revoked_at OR NEW.revoked_by_user_id <> OLD.revoked_by_user_id))',
            '(NEW.revoked_at IS NULL AND NEW.revoked_by_user_id IS NOT NULL)',
            '(NEW.revoked_at IS NOT NULL AND (NEW.revoked_by_user_id IS NULL OR NOT EXISTS (SELECT 1 FROM tenant_user tu WHERE tu.user_id=NEW.revoked_by_user_id AND tu.tenant_id=NEW.tenant_id)))',
        ]), 'Published plan snapshot is immutable');
        MigrationGuard::create('patient_plan_publication_delete_guard', 'patient_treatment_plan_publications', 'delete', '1 = 1', 'Patient plan publication history is retained');

        Schema::create('patient_intake_submissions', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained('patient')->restrictOnDelete();
            $table->foreignId('patient_principal_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_principal_link_id')->constrained()->restrictOnDelete();
            $table->string('form_version', 40);
            $table->string('consent_version', 40);
            $table->timestamp('consented_at', 6);
            $table->char('idempotency_hash', 64);
            $table->char('payload_hash', 64);
            $table->longText('answers');
            $table->timestamp('submitted_at', 6);
            $table->unique(['tenant_id', 'patient_principal_link_id', 'idempotency_hash'], 'patient_intake_idempotency_unique');
            $table->index(['tenant_id', 'patient_id', 'submitted_at'], 'patient_intake_patient_history_idx');
        });
        MigrationGuard::create('patient_intake_insert_guard', 'patient_intake_submissions', 'insert', implode(' OR ', [
            'NEW.form_version <> \'patient-intake-v1\'', 'NEW.consent_version <> \'patient-intake-consent-v1\'',
            'NEW.consented_at > NEW.submitted_at',
            'NOT EXISTS (SELECT 1 FROM patient_principal_links l JOIN patient p ON p.id=l.patient_id AND p.tenant_id=l.tenant_id JOIN patient_principals principal ON principal.id=l.patient_principal_id JOIN tenants t ON t.id=l.tenant_id WHERE l.id=NEW.patient_principal_link_id AND l.tenant_id=NEW.tenant_id AND l.patient_id=NEW.patient_id AND l.patient_principal_id=NEW.patient_principal_id AND l.status=\'active\' AND (l.authority_expires_at IS NULL OR l.authority_expires_at > CURRENT_TIMESTAMP) AND (l.relationship_type=\'self\' OR (l.relationship_type=\'guardian\' AND l.authority_verified_at IS NOT NULL AND l.authority_type IN (\'parent\',\'legal_guardian\',\'court_order\'))) AND p.archived_at IS NULL AND principal.status=\'active\' AND t.active=TRUE)',
            'LENGTH(NEW.idempotency_hash) <> 64 OR LENGTH(NEW.payload_hash) <> 64',
        ]), 'Patient intake submission does not match active relationship');
        MigrationGuard::create('patient_intake_update_guard', 'patient_intake_submissions', 'update', '1 = 1', 'Patient intake submissions are immutable');
        MigrationGuard::create('patient_intake_delete_guard', 'patient_intake_submissions', 'delete', '1 = 1', 'Patient intake submissions are retained');

        Schema::create('patient_document_access_grants', function (Blueprint $table): void {
            $table->id();
            $table->uuid('public_id')->unique();
            $table->foreignId('tenant_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained('patient')->restrictOnDelete();
            $table->foreignId('patient_principal_link_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_document_id')->constrained('patient_documents')->restrictOnDelete();
            $table->foreignId('granted_by_user_id')->constrained('users')->restrictOnDelete();
            $table->timestamp('granted_at', 6);
            $table->timestamp('expires_at', 6);
            $table->foreignId('revoked_by_user_id')->nullable()->constrained('users')->restrictOnDelete();
            $table->timestamp('revoked_at', 6)->nullable();
            $table->index(['tenant_id', 'patient_principal_link_id', 'revoked_at', 'expires_at'], 'patient_document_grant_active_idx');
        });
        $tooLongGrant = match (DB::getDriverName()) {
            'pgsql' => "NEW.expires_at > NEW.granted_at + INTERVAL '30 days'",
            'mysql' => 'NEW.expires_at > NEW.granted_at + INTERVAL 30 DAY',
            'sqlite' => "NEW.expires_at > datetime(NEW.granted_at, '+30 days')",
            default => '1 = 1',
        };
        MigrationGuard::create('patient_document_grant_insert_guard', 'patient_document_access_grants', 'insert', implode(' OR ', [
            'NEW.expires_at <= NEW.granted_at', $tooLongGrant,
            'NEW.revoked_at IS NOT NULL OR NEW.revoked_by_user_id IS NOT NULL',
            'EXISTS (SELECT 1 FROM patient_document_access_grants active WHERE active.tenant_id=NEW.tenant_id AND active.patient_principal_link_id=NEW.patient_principal_link_id AND active.patient_document_id=NEW.patient_document_id AND active.revoked_at IS NULL AND active.expires_at > CURRENT_TIMESTAMP)',
            'NOT EXISTS (SELECT 1 FROM patient_principal_links l WHERE l.id=NEW.patient_principal_link_id AND l.tenant_id=NEW.tenant_id AND l.patient_id=NEW.patient_id AND l.status=\'active\' AND (l.authority_expires_at IS NULL OR l.authority_expires_at > CURRENT_TIMESTAMP) AND (l.relationship_type=\'self\' OR (l.relationship_type=\'guardian\' AND l.authority_verified_at IS NOT NULL AND l.authority_type IN (\'parent\',\'legal_guardian\',\'court_order\'))))',
            'NOT EXISTS (SELECT 1 FROM patient_documents d JOIN document_versions v ON v.document_id=d.id AND v.tenant_id=d.tenant_id JOIN document_series s ON s.id=v.series_id AND s.tenant_id=v.tenant_id JOIN document_protections p ON p.version_id=v.id AND p.tenant_id=v.tenant_id WHERE d.id=NEW.patient_document_id AND d.tenant_id=NEW.tenant_id AND d.patient_id=NEW.patient_id AND d.clinical_note_id IS NULL AND d.archived_at IS NULL AND d.deleted_at IS NULL AND d.purged_at IS NULL AND s.owner_scope=\'patient\' AND s.classification=\'clinical\' AND v.scan_status=\'clean\' AND p.quarantined=FALSE AND p.purge_state=\'retained\' AND NOT EXISTS (SELECT 1 FROM document_evidence_links link JOIN document_versions linked_version ON linked_version.id=link.version_id WHERE linked_version.series_id=v.series_id))',
            'NOT EXISTS (SELECT 1 FROM tenant_user tu WHERE tu.user_id=NEW.granted_by_user_id AND tu.tenant_id=NEW.tenant_id)',
        ]), 'Patient document grant requires a clean document and active patient relationship');
        MigrationGuard::create('patient_document_grant_update_guard', 'patient_document_access_grants', 'update', implode(' OR ', [
            'NEW.tenant_id <> OLD.tenant_id', 'NEW.public_id <> OLD.public_id', 'NEW.patient_id <> OLD.patient_id',
            'NEW.patient_principal_link_id <> OLD.patient_principal_link_id', 'NEW.patient_document_id <> OLD.patient_document_id',
            'NEW.granted_by_user_id <> OLD.granted_by_user_id', 'NEW.granted_at <> OLD.granted_at', 'NEW.expires_at <> OLD.expires_at',
            '(OLD.revoked_at IS NOT NULL AND (NEW.revoked_at <> OLD.revoked_at OR NEW.revoked_by_user_id <> OLD.revoked_by_user_id))',
            '(NEW.revoked_at IS NULL AND NEW.revoked_by_user_id IS NOT NULL)',
            '(NEW.revoked_at IS NOT NULL AND (NEW.revoked_by_user_id IS NULL OR NOT EXISTS (SELECT 1 FROM tenant_user tu WHERE tu.user_id=NEW.revoked_by_user_id AND tu.tenant_id=NEW.tenant_id)))',
        ]), 'Patient document grant identity is immutable');
        MigrationGuard::create('patient_document_grant_delete_guard', 'patient_document_access_grants', 'delete', '1 = 1', 'Patient document grant history is retained');
    }

    public function down(): void
    {
        foreach (['patient_treatment_plan_publications', 'patient_intake_submissions', 'patient_document_access_grants'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->exists()) {
                throw new RuntimeException('Retain patient content approval, intake, and access evidence; rollback requires a retention plan.');
            }
        }
        foreach ([
            ['patient_treatment_plan_publications', 'patient_plan_publication_insert_guard', 'patient_plan_publication_update_guard', 'patient_plan_publication_delete_guard'],
            ['patient_intake_submissions', 'patient_intake_insert_guard', 'patient_intake_update_guard', 'patient_intake_delete_guard'],
            ['patient_document_access_grants', 'patient_document_grant_insert_guard', 'patient_document_grant_update_guard', 'patient_document_grant_delete_guard'],
        ] as [$table, $insert, $update, $delete]) {
            MigrationGuard::drop($insert, $table);
            MigrationGuard::drop($update, $table);
            MigrationGuard::drop($delete, $table);
        }
        Schema::dropIfExists('patient_document_access_grants');
        Schema::dropIfExists('patient_intake_submissions');
        Schema::dropIfExists('patient_treatment_plan_publications');
    }
};
