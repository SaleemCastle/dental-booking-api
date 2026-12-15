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
        Schema::table('communication_consents', function (Blueprint $table): void {
            $table->foreignId('captured_by_patient_principal_id')->nullable()->after('captured_by_patient_id')
                ->constrained('patient_principals')->restrictOnDelete();
            $table->foreignId('captured_by_patient_link_id')->nullable()->after('captured_by_patient_principal_id')
                ->constrained('patient_principal_links')->restrictOnDelete();
        });

        MigrationGuard::drop('consent_insert_guard', 'communication_consents');
        MigrationGuard::create(
            'consent_insert_guard', 'communication_consents', 'insert',
            "NOT EXISTS (SELECT 1 FROM patient WHERE id = NEW.patient_id AND tenant_id = NEW.tenant_id) OR "
            ."NOT ((NEW.capture_actor_type = 'staff' AND NEW.captured_by IS NOT NULL AND NEW.captured_by_patient_id IS NULL AND NEW.captured_by_patient_principal_id IS NULL AND NEW.captured_by_patient_link_id IS NULL AND EXISTS (SELECT 1 FROM tenant_user WHERE user_id = NEW.captured_by AND tenant_id = NEW.tenant_id)) OR "
            ."(NEW.capture_actor_type = 'patient' AND NEW.captured_by IS NULL AND NEW.captured_by_patient_id = NEW.patient_id AND NEW.captured_by_patient_principal_id IS NOT NULL AND NEW.captured_by_patient_link_id IS NOT NULL AND NEW.source = 'patient_portal' AND EXISTS (SELECT 1 FROM patient_principal_links WHERE id = NEW.captured_by_patient_link_id AND tenant_id = NEW.tenant_id AND patient_id = NEW.patient_id AND patient_principal_id = NEW.captured_by_patient_principal_id AND relationship_type = 'self' AND status = 'active' AND (authority_expires_at IS NULL OR authority_expires_at > CURRENT_TIMESTAMP))) OR "
            ."(NEW.capture_actor_type = 'guardian' AND NEW.captured_by IS NULL AND NEW.captured_by_patient_id IS NULL AND NEW.captured_by_patient_principal_id IS NOT NULL AND NEW.captured_by_patient_link_id IS NOT NULL AND NEW.source = 'patient_portal' AND EXISTS (SELECT 1 FROM patient_principal_links WHERE id = NEW.captured_by_patient_link_id AND tenant_id = NEW.tenant_id AND patient_id = NEW.patient_id AND patient_principal_id = NEW.captured_by_patient_principal_id AND relationship_type = 'guardian' AND status = 'active' AND authority_verified_at IS NOT NULL AND (authority_expires_at IS NULL OR authority_expires_at > CURRENT_TIMESTAMP))) OR "
            ."(NEW.capture_actor_type = 'staff' AND NEW.captured_by IS NULL AND NEW.source = 'legacy_import' AND NEW.legacy_preference_id IS NOT NULL AND NEW.captured_by_patient_id IS NULL AND NEW.captured_by_patient_principal_id IS NULL AND NEW.captured_by_patient_link_id IS NULL AND EXISTS (SELECT 1 FROM patient_messaging_preferences WHERE id = NEW.legacy_preference_id AND patient_id = NEW.patient_id AND tenant_id = NEW.tenant_id))) OR "
            ."(NEW.legacy_preference_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM patient_messaging_preferences WHERE id = NEW.legacy_preference_id AND patient_id = NEW.patient_id AND tenant_id = NEW.tenant_id)) OR "
            ."NEW.status NOT IN ('granted','declined','withdrawn','revoked') OR NEW.channel NOT IN ('in_app','email','sms') OR NEW.version < 1 OR "
            ."NOT ((NEW.purpose = 'transactional' AND NEW.scope IN ('appointments','billing','payment_receipts')) OR (NEW.purpose = 'clinical' AND NEW.scope = 'follow_up') OR (NEW.purpose = 'general' AND NEW.scope = 'non_essential'))",
            'Invalid consent record'
        );
    }

    public function down(): void
    {
        if (DB::table('communication_consents')->where('source', 'patient_portal')->exists()) {
            throw new RuntimeException('Retain patient portal consent attribution; export and migrate evidence before rollback.');
        }

        MigrationGuard::drop('consent_insert_guard', 'communication_consents');
        MigrationGuard::create(
            'consent_insert_guard', 'communication_consents', 'insert',
            "NOT EXISTS (SELECT 1 FROM patient WHERE id = NEW.patient_id AND tenant_id = NEW.tenant_id) OR "
            ."NOT ((NEW.capture_actor_type = 'staff' AND NEW.captured_by IS NOT NULL AND NEW.captured_by_patient_id IS NULL AND NOT (NOT EXISTS (SELECT 1 FROM tenant_user WHERE user_id = NEW.captured_by AND tenant_id = NEW.tenant_id))) OR "
            ."(NEW.capture_actor_type = 'patient' AND NEW.captured_by IS NULL AND NEW.captured_by_patient_id IS NOT NULL AND NEW.captured_by_patient_id = NEW.patient_id AND NEW.source = 'patient_portal')) OR "
            ."(NEW.legacy_preference_id IS NOT NULL AND NOT EXISTS (SELECT 1 FROM patient_messaging_preferences WHERE id = NEW.legacy_preference_id AND patient_id = NEW.patient_id AND tenant_id = NEW.tenant_id)) OR "
            ."NEW.status NOT IN ('granted','declined','withdrawn','revoked') OR NEW.channel NOT IN ('in_app','email','sms') OR NEW.version < 1 OR "
            ."NOT ((NEW.purpose = 'transactional' AND NEW.scope IN ('appointments','billing','payment_receipts')) OR (NEW.purpose = 'clinical' AND NEW.scope = 'follow_up') OR (NEW.purpose = 'general' AND NEW.scope = 'non_essential'))",
            'Invalid consent record'
        );
        Schema::table('communication_consents', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('captured_by_patient_link_id');
            $table->dropConstrainedForeignId('captured_by_patient_principal_id');
        });
    }
};
