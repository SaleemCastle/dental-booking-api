<?php

namespace Tests\Feature;

use App\Documents\DocumentStorage;
use App\Documents\EvidenceScanner;
use App\Models\Patient;
use App\Models\PatientDocument;
use App\Models\PatientPrincipal;
use App\Models\PatientPrincipalLink;
use App\Models\PatientTreatmentPlanPublication;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TreatmentPlan;
use App\Models\TreatmentPlanItem;
use App\Models\User;
use App\Services\PatientApiTokenService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PatientContentAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('clinical_documents');
        $this->app->instance(EvidenceScanner::class, new class implements EvidenceScanner {
            public function scan(UploadedFile $file): array { return ['status' => 'clean', 'reference' => 'test-policy-v1']; }
        });
    }

    public function test_intake_is_versioned_encrypted_idempotent_and_plan_publication_is_explicit(): void
    {
        [$tenant, $patient, $principal, $token, $ref, $admin] = $this->patientSession();
        $plan = app(TenantContext::class)->run($tenant, function () use ($patient) {
            $plan = TreatmentPlan::factory()->create(['patient_id' => $patient->id, 'status' => 'active', 'title' => 'Approved restorative care', 'notes' => 'Staff-only clinical note']);
            TreatmentPlanItem::factory()->create(['treatment_plan_id' => $plan->id]);
            return $plan;
        });

        $this->withToken($token)->getJson("/api/patient/v1/patients/$ref/treatment-plans")
            ->assertOk()->assertJsonCount(0, 'data.treatment_plans');
        Sanctum::actingAs($admin);
        $this->postJson("/api/treatment-plans/{$plan->id}/patient-publication")->assertCreated();
        Sanctum::actingAs($principal, 'patient');
        $this->withToken($token)->getJson("/api/patient/v1/patients/$ref/treatment-plans")
            ->assertOk()->assertJsonPath('data.treatment_plans.0.title', 'Approved restorative care')
            ->assertJsonMissingPath('data.treatment_plans.0.notes')->assertJsonMissingPath('data.treatment_plans.0.patient_id');

        $payload = [
            'consent_version' => 'patient-intake-consent-v1', 'consent_acknowledged' => true,
            'idempotency_key' => 'intake-2026-01', 'responses' => ['allergies' => ['Penicillin'], 'dental_concerns' => 'Tooth sensitivity'],
        ];
        $response = $this->withToken($token)->postJson("/api/patient/v1/patients/$ref/intake/submissions", $payload)
            ->assertCreated()->assertJsonPath('data.submission.form_version', 'patient-intake-v1')
            ->assertJsonPath('data.submission.responses.allergies.0', 'Penicillin');
        $this->withToken($token)->postJson("/api/patient/v1/patients/$ref/intake/submissions", $payload)
            ->assertCreated()->assertJsonPath('data.submission.submission_ref', $response->json('data.submission.submission_ref'));
        $raw = DB::table('patient_intake_submissions')->value('answers');
        $this->assertStringNotContainsString('Penicillin', $raw);
        $this->assertDatabaseCount('patient_intake_submissions', 1);

        Sanctum::actingAs($admin);
        $this->patchJson("/api/treatment-plans/{$plan->id}", ['title' => 'Updated care proposal'])->assertOk();
        $this->assertDatabaseHas('patient_treatment_plan_publications', ['treatment_plan_id' => $plan->id, 'revoked_by_user_id' => $admin->id]);
    }

    public function test_only_explicit_clean_document_grant_can_issue_a_short_lived_patient_download(): void
    {
        [$tenant, $patient, , $token, $ref, $admin] = $this->patientSession();
        Sanctum::actingAs($admin);
        $permission = Permission::firstOrCreate(['slug' => 'patient_documents.share'], ['name' => 'Share patient documents', 'resource' => 'patient_documents', 'action' => 'share']);
        app(TenantContext::class)->run($tenant, function () use ($admin, $permission): void {
            $admin->roles()->firstOrFail()->permissions()->syncWithoutDetaching([$permission->id]);
        });
        $upload = $this->postJson("/api/patients/{$patient->id}/documents", ['file' => UploadedFile::fake()->createWithContent('care-summary.pdf', $this->pdf())])
            ->assertCreated();
        $document = PatientDocument::findOrFail($upload->json('data.document.id'));
        $grant = $this->postJson("/api/patients/{$patient->id}/documents/{$document->id}/patient-access", [
            'patient_ref' => $ref, 'expires_at' => now('UTC')->addDays(2)->toISOString(),
        ])->assertCreated()->json('data.grant.grant_ref');

        $this->withToken($token)->getJson("/api/patient/v1/patients/$ref/documents")
            ->assertOk()->assertJsonPath('data.documents.0.document_ref', $grant)
            ->assertJsonMissingPath('data.documents.0.patient_document_id');
        $link = $this->withToken($token)->postJson("/api/patient/v1/patients/$ref/documents/$grant/download-link")
            ->assertOk()->json('data.download.url');
        $this->withToken($token)->get($link)->assertOk()->assertHeader('Content-Type', 'application/pdf');

        Sanctum::actingAs($admin);
        $this->deleteJson("/api/patients/{$patient->id}/documents/{$document->id}/patient-access/".DB::table('patient_document_access_grants')->value('id'))->assertOk();
        $this->withToken($token)->get($link)->assertNotFound();
        $this->withToken($token)->postJson("/api/patient/v1/patients/$ref/documents/$grant/download-link")->assertNotFound();
    }

    private function patientSession(): array
    {
        $tenant = Tenant::factory()->create();
        $admin = User::factory()->forTenant($tenant)->create();
        app(TenantContext::class)->run($tenant, function () use ($tenant, $admin): void {
            $role = $tenant->roles()->firstOrCreate(['slug' => Role::ADMIN], ['name' => 'Admin']);
            $admin->roles()->attach($role);
        });
        $patient = app(TenantContext::class)->run($tenant, fn () => Patient::factory()->create());
        $principal = new PatientPrincipal;
        $principal->email = fake()->unique()->safeEmail();
        $principal->password = 'Correct-password-123';
        $principal->status = 'active';
        $principal->email_verified_at = now();
        $principal->save();
        $ref = (string) Str::uuid();
        app(TenantContext::class)->run($tenant, fn () => PatientPrincipalLink::create([
            'public_id' => $ref, 'tenant_id' => $tenant->id, 'patient_id' => $patient->id,
            'patient_principal_id' => $principal->id, 'relationship_type' => 'self', 'status' => 'active',
            'verification_method' => 'in_person', 'verified_by_user_id' => $admin->id, 'verified_at' => now(),
        ]));
        $token = app(PatientApiTokenService::class)->issue($principal, 'content-test')['plain_text_token'];

        return [$tenant, $patient, $principal, $token, $ref, $admin];
    }

    private function pdf(): string
    {
        return "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    }
}
