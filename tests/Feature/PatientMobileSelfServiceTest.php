<?php

namespace Tests\Feature;

use App\Models\Patient;
use App\Models\PatientContact;
use App\Models\PatientPrincipal;
use App\Models\PatientPrincipalLink;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PatientApiTokenService;
use App\Services\PatientInsuranceWorkflow;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PatientMobileSelfServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_profile_is_link_scoped_and_only_allows_low_risk_address_edits(): void
    {
        [$tenant, $patient, $token, $ref, , $principal] = $this->patientSession();
        [, , , $otherRef] = $this->patientSession($tenant);

        $this->withToken($token)->getJson("/api/patient/v1/patients/$ref/profile")
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.patient.patient_ref', $ref)
            ->assertJsonPath('data.patient.profile.first_name', $patient->firstName)
            ->assertJsonMissingPath('data.patient.profile.notes')
            ->assertJsonMissingPath('data.patient.profile.allergies');

        $this->withToken($token)->patchJson("/api/patient/v1/patients/$ref/profile", ['city' => 'New Town'])
            ->assertOk()->assertJsonPath('data.patient.profile.city', 'New Town');
        $this->withToken($token)->patchJson("/api/patient/v1/patients/$ref/profile", ['first_name' => 'Changed'])
            ->assertUnprocessable();
        $this->withToken($token)->patchJson("/api/patient/v1/patients/$ref/profile", ['email' => 'new@example.test'])
            ->assertUnprocessable();
        $this->withToken($token)->getJson("/api/patient/v1/patients/$otherRef/profile")->assertNotFound();
        $this->withToken($token)->getJson("/api/patient/v1/patients/$ref/profile?patient_id={$patient->id}")->assertUnprocessable();
        $this->assertSame('New Town', $patient->fresh()->city);
        $this->assertDatabaseHas('patient_auth_events', [
            'patient_principal_id' => $principal->id, 'tenant_id' => $tenant->id,
            'action' => 'patient.profile.updated', 'outcome' => 'allowed',
        ]);
    }

    public function test_guardian_can_access_only_while_verified_authority_is_current(): void
    {
        [$tenant, $patient, $token, $ref, $user, $principal] = $this->patientSession(relationship: 'guardian');
        $this->withToken($token)->getJson("/api/patient/v1/patients/$ref/profile")
            ->assertOk()->assertJsonPath('data.patient.relationship', 'guardian');

        $expiredPatient = app(TenantContext::class)->run($tenant, fn () => Patient::factory()->create());
        $expiredRef = (string) \Illuminate\Support\Str::uuid();
        app(TenantContext::class)->run($tenant, function () use ($principal, $expiredPatient, $user, $expiredRef): void {
            PatientPrincipalLink::create([
                'public_id' => $expiredRef, 'tenant_id' => $expiredPatient->tenant_id, 'patient_id' => $expiredPatient->id,
                'patient_principal_id' => $principal->id, 'relationship_type' => 'guardian', 'status' => 'active',
                'verification_method' => 'in_person', 'verified_by_user_id' => $user->id, 'verified_at' => now(),
                'authority_type' => 'court_order', 'authority_reference' => 'AUTH-1',
                'authority_verification_method' => 'document_review', 'authority_verified_by_user_id' => $user->id,
                'authority_verified_at' => now(), 'authority_expires_at' => now()->subMinute(),
            ]);
        });
        $this->withToken($token)->getJson("/api/patient/v1/patients/$expiredRef/profile")->assertNotFound();
    }

    public function test_contact_change_requires_later_clinic_verification_and_does_not_enable_delivery(): void
    {
        [, $patient, $token, $ref] = $this->patientSession();
        $this->withToken($token)->postJson("/api/patient/v1/patients/$ref/contact-verification-requests", [
            'channel' => 'email', 'address' => 'new-contact@example.test', 'authorized_events' => ['unapproved.event'],
        ])->assertUnprocessable();
        $response = $this->withToken($token)->postJson("/api/patient/v1/patients/$ref/contact-verification-requests", [
            'channel' => 'email', 'address' => 'new-contact@example.test', 'authorized_events' => ['appointment.reminder'],
        ])->assertStatus(202)->assertJsonPath('data.contact.status', 'pending_verification')
            ->assertJsonMissingPath('data.contact.address');

        $contact = PatientContact::withoutGlobalScope('tenant')->where('tenant_id', $patient->tenant_id)->where('patient_id', $patient->id)->firstOrFail();
        $this->assertNull($contact->verified_at);
        $this->assertSame(['appointment.reminder'], $contact->authorized_events);
        $this->assertNotSame('new-contact@example.test', DB::table('patient_contacts')->where('id', $contact->id)->value('address'));
        $this->assertSame($contact->id, $response->json('data.contact.id'));
    }

    public function test_insurance_summary_is_paginated_and_never_returns_policy_identifiers(): void
    {
        [$tenant, $patient, $token, $ref] = $this->patientSession();
        [$staff, $role] = app(TenantContext::class)->run($tenant, function () use ($tenant): array {
            $staff = User::factory()->forTenant($tenant)->create();
            $role = Role::firstOrCreate(['slug' => 'p7-mobile-insurance-'.$staff->id], ['name' => 'P7 mobile insurance test']);
            $staff->roles()->attach($role);
            foreach (['patients.view', 'patient_insurance.view', 'patient_insurance.manage'] as $slug) {
                $permission = Permission::firstOrCreate(['slug' => $slug], ['name' => $slug]);
                $role->permissions()->syncWithoutDetaching([$permission->id]);
            }

            return [$staff, $role];
        });
        app(TenantContext::class)->run($tenant, function () use ($staff, $patient): void {
            $workflow = app(PatientInsuranceWorkflow::class);
            $association = $workflow->create($patient, ['unverified_insurer_name' => 'Canopy', 'coverage_priority' => 1], $staff);
            $workflow->revisePolicy($patient, $association, [
                'expected_version' => 0, 'reason' => 'Patient provided member card',
                'policy_number' => 'PRIVATE-POLICY-123', 'membership_id' => 'PRIVATE-MEMBER-456',
                'effective_date' => '2026-01-01', 'expiry_date' => '2026-12-31',
            ], $staff);
        });
        $response = $this->withToken($token)->getJson("/api/patient/v1/patients/$ref/insurance?per_page=1")
            ->assertOk()->assertJsonPath('meta.pagination.perPage', 1)->assertJsonPath('meta.pagination.total', 1)
            ->assertJsonPath('data.insurance.0.insurer_name', 'Canopy')
            ->assertJsonPath('data.insurance.0.effective_date', '2026-01-01')
            ->assertJsonMissingPath('data.insurance.0.patient_id')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringNotContainsString('PRIVATE-POLICY-123', $response->getContent());
        $this->assertStringNotContainsString('PRIVATE-MEMBER-456', $response->getContent());
    }

    public function test_patient_and_guardian_consents_are_versioned_and_guardian_attribution_is_explicit(): void
    {
        [, $patient, $selfToken, $selfRef] = $this->patientSession();
        $data = [
            'purpose' => 'transactional', 'scope' => 'appointments', 'channel' => 'email',
            'status' => 'granted', 'text_version' => 'appointment-v1',
            'acknowledged_text' => 'I agree to appointment communications by email.',
        ];
        $this->withToken($selfToken)->postJson("/api/patient/v1/patients/$selfRef/consents", $data)
            ->assertCreated()->assertJsonPath('data.consent.version', 1);
        $this->withToken($selfToken)->getJson("/api/patient/v1/patients/$selfRef/consents")
            ->assertOk()->assertJsonCount(1, 'data.consents')->assertJsonMissingPath('data.consents.0.acknowledged_text');
        $this->assertDatabaseHas('communication_consents', [
            'patient_id' => $patient->id, 'capture_actor_type' => 'patient',
            'captured_by_patient_id' => $patient->id, 'source' => 'patient_portal', 'version' => 1,
        ]);

        [$tenant, $child, $guardianToken, $guardianRef, , $guardian] = $this->patientSession(relationship: 'guardian');
        $this->withToken($guardianToken)->postJson("/api/patient/v1/patients/$guardianRef/consents", [
            ...$data, 'captured_by_patient_principal_id' => $guardian->id + 100, 'captured_by_patient_link_id' => 999,
        ])->assertUnprocessable();
        $this->withToken($guardianToken)->postJson("/api/patient/v1/patients/$guardianRef/consents", [...$data, 'status' => 'withdrawn'])
            ->assertCreated()->assertJsonPath('data.consent.version', 1);
        $this->assertDatabaseHas('communication_consents', [
            'patient_id' => $child->id, 'capture_actor_type' => 'guardian',
            'captured_by_patient_id' => null, 'captured_by_patient_principal_id' => $guardian->id,
            'source' => 'patient_portal', 'status' => 'withdrawn',
        ]);
        $this->assertDatabaseHas('patient_auth_events', [
            'patient_principal_id' => $guardian->id, 'tenant_id' => $tenant->id,
            'action' => 'patient.consent.recorded', 'outcome' => 'allowed',
        ]);
    }

    private function patientSession(?Tenant $tenant = null, string $relationship = 'self'): array
    {
        $tenant ??= Tenant::factory()->create();
        $user = User::factory()->forTenant($tenant)->create();
        $patient = app(TenantContext::class)->run($tenant, fn () => Patient::factory()->create());
        $principal = new PatientPrincipal;
        $principal->email = fake()->unique()->safeEmail();
        $principal->password = 'Correct-password-123';
        $principal->status = 'active';
        $principal->email_verified_at = now();
        $principal->save();
        $ref = (string) \Illuminate\Support\Str::uuid();
        app(TenantContext::class)->run($tenant, fn () => PatientPrincipalLink::create([
            'public_id' => $ref, 'tenant_id' => $tenant->id, 'patient_id' => $patient->id,
            'patient_principal_id' => $principal->id, 'relationship_type' => $relationship, 'status' => 'active',
            'verification_method' => 'in_person', 'verified_by_user_id' => $user->id, 'verified_at' => now(),
            ...($relationship === 'guardian' ? [
                'authority_type' => 'legal_guardian', 'authority_reference' => 'AUTH-TEST',
                'authority_verification_method' => 'document_review', 'authority_verified_by_user_id' => $user->id,
                'authority_verified_at' => now(),
            ] : []),
        ]));
        $token = app(PatientApiTokenService::class)->issue($principal, 'test-device')['plain_text_token'];

        return [$tenant, $patient, $token, $ref, $user, $principal];
    }

}
