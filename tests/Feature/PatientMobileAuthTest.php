<?php

namespace Tests\Feature;

use App\Models\Patient;
use App\Models\PatientApiToken;
use App\Models\PatientPrincipal;
use App\Models\PatientPrincipalLink;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PatientApiTokenService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class PatientMobileAuthTest extends TestCase
{
    use RefreshDatabase;

    public function test_login_does_not_reveal_unknown_or_ineligible_patient_accounts(): void
    {
        $this->postJson('/api/patient/v1/auth/sessions', [
            'email' => 'missing@example.test', 'password' => 'wrong-password',
        ])->assertUnauthorized()->assertJsonPath('message', 'The provided credentials are invalid.');

        $principal = new PatientPrincipal;
        $principal->email = 'inactive@example.test';
        $principal->password = Hash::make('Correct-password-123');
        $principal->status = 'disabled';
        $principal->email_verified_at = now();
        $principal->save();

        $this->postJson('/api/patient/v1/auth/sessions', [
            'email' => 'inactive@example.test', 'password' => 'Correct-password-123',
        ])->assertUnauthorized()->assertJsonPath('message', 'The provided credentials are invalid.');

        $this->assertDatabaseHas('patient_auth_events', ['action' => 'session.login', 'outcome' => 'denied']);
    }

    public function test_patient_token_requires_active_clinic_relationship_and_rejects_client_scope(): void
    {
        [$tenant, $patient, $principal, $token, $user] = $this->createPatientSession();
        $this->withToken($token)->getJson('/api/patient/v1/patients')
            ->assertOk()->assertHeader('X-Tenant-Id', (string) $tenant->id)
            ->assertJsonPath('data.patients.0.first_name', $patient->firstName);

        $this->withToken($token)->getJson('/api/patient/v1/patients?tenant_id='.$tenant->id)
            ->assertUnprocessable();
        $this->withToken($token)->withHeader('X-Tenant-Id', (string) ($tenant->id + 1))
            ->getJson('/api/patient/v1/patients')->assertForbidden();

        PatientPrincipalLink::withoutGlobalScope('tenant')->where('patient_principal_id', $principal->id)->update([
            'status' => 'revoked', 'revoked_by_user_id' => $user->id,
            'revoked_at' => now(), 'revocation_reason' => 'clinic_revoked',
        ]);
        $this->withToken($token)->getJson('/api/patient/v1/me')->assertUnauthorized();
    }

    public function test_rotated_token_replay_revokes_remaining_family_sessions(): void
    {
        [, , $principal, $token] = $this->createPatientSession();
        $current = PatientApiToken::where('token_hash', hash('sha256', $token))->firstOrFail();
        $replacement = app(PatientApiTokenService::class)->rotate($current, $principal);

        $this->withToken($token)->getJson('/api/patient/v1/me')->assertUnauthorized();
        $this->assertNotNull($replacement['token']->fresh()->revoked_at);
        $this->assertDatabaseHas('patient_auth_events', ['action' => 'token.replay_detected', 'outcome' => 'denied']);
    }

    public function test_patient_and_staff_authentication_guards_are_isolated(): void
    {
        [, , , $patientToken] = $this->createPatientSession();
        $this->withToken($patientToken)->getJson('/api/user')->assertUnauthorized();

        $staff = User::factory()->create();
        $this->withHeader('Authorization', 'Bearer staff-session-token')
            ->actingAs($staff, 'sanctum')->getJson('/api/patient/v1/me')->assertUnauthorized();
    }

    private function createPatientSession(): array
    {
        $tenant = Tenant::factory()->create();
        $user = User::factory()->forTenant($tenant)->create();
        $patient = app(TenantContext::class)->run($tenant, fn () => Patient::factory()->create());
        $principal = new PatientPrincipal;
        $principal->email = fake()->unique()->safeEmail();
        $principal->password = 'Correct-password-123';
        $principal->status = 'active';
        $principal->email_verified_at = now();
        $principal->save();
        app(TenantContext::class)->run($tenant, fn () => PatientPrincipalLink::create([
            'public_id' => (string) \Illuminate\Support\Str::uuid(),
            'tenant_id' => $tenant->id,
            'patient_id' => $patient->id,
            'patient_principal_id' => $principal->id,
            'relationship_type' => 'self',
            'status' => 'active',
            'verification_method' => 'in_person',
            'verified_by_user_id' => $user->id,
            'verified_at' => now(),
        ]));
        $session = app(PatientApiTokenService::class)->issue($principal, 'test-device');

        return [$tenant, $patient, $principal, $session['plain_text_token'], $user];
    }
}
