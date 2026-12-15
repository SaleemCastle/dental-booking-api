<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Dentist;
use App\Models\Patient;
use App\Models\PatientAppointmentPolicy;
use App\Models\PatientPrincipal;
use App\Models\PatientPrincipalLink;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PatientApiTokenService;
use App\Services\PatientAppointmentService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PatientMobileAppointmentTest extends TestCase
{
    use RefreshDatabase;

    public function test_appointments_are_scoped_to_the_live_patient_relationship_and_return_a_minimal_summary(): void
    {
        [$tenant, $patient, $token, $ref] = $this->patientSession();
        [$otherPatient, $otherRef] = $this->linkedPatient($tenant);
        $appointment = app(TenantContext::class)->run($tenant, fn () => Appointment::factory()->for($patient)->create([
            'appointment_date_time' => now()->addDays(3), 'status' => 'scheduled', 'description' => 'private clinical notes must not be returned',
        ]));
        $otherAppointment = app(TenantContext::class)->run($tenant, fn () => Appointment::factory()->for($otherPatient)->create([
            'appointment_date_time' => now()->addDays(4), 'status' => 'scheduled',
        ]));

        $response = $this->withToken($token)->getJson("/api/patient/v1/patients/$ref/appointments")
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(1, 'data.appointments')
            ->assertJsonPath('data.appointments.0.appointment_id', $appointment->id)
            ->assertJsonMissingPath('data.appointments.0.description')
            ->assertJsonMissingPath('data.appointments.0.patient_id');
        $this->assertStringNotContainsString('private clinical notes', $response->getContent());

        $this->withToken($token)->getJson("/api/patient/v1/patients/$ref/appointments/{$otherAppointment->id}")->assertNotFound();
        $this->withToken($token)->getJson("/api/patient/v1/patients/$otherRef/appointments")->assertNotFound();
    }

    public function test_patient_booking_requests_are_pending_and_disabled_until_a_clinic_explicitly_enables_them(): void
    {
        [$tenant, $patient, $token, $ref, $staff] = $this->patientSession();
        $dentist = app(TenantContext::class)->run($tenant, fn () => Dentist::factory()->create());
        $requestedAt = now('UTC')->addDays(3)->startOfHour()->toIso8601String();
        $payload = ['kind' => 'booking', 'preferred_dentist_id' => $dentist->id, 'requested_at' => $requestedAt];

        $this->withToken($token)->postJson("/api/patient/v1/patients/$ref/appointment-requests", $payload)->assertUnprocessable();
        app(TenantContext::class)->run($tenant, fn () => app(PatientAppointmentService::class)->updatePolicy($tenant->id, [
            'self_service_enabled' => true, 'minimum_notice_hours' => 12, 'maximum_days_ahead' => 60,
            'cancellation_notice_hours' => 24, 'reschedule_notice_hours' => 24,
        ], $staff));

        $response = $this->withToken($token)->postJson("/api/patient/v1/patients/$ref/appointment-requests", $payload)
            ->assertStatus(202)->assertJsonPath('data.request.status', 'pending')->assertJsonPath('data.request.kind', 'booking');
        $requestRef = $response->json('data.request.request_ref');
        $this->assertDatabaseHas('patient_appointment_requests', [
            'public_id' => $requestRef, 'tenant_id' => $tenant->id, 'patient_id' => $patient->id,
            'kind' => 'booking', 'status' => 'pending',
        ]);
        $this->assertDatabaseCount('appointment', 0);
        $this->withToken($token)->getJson("/api/patient/v1/patients/$ref/appointment-requests")
            ->assertOk()->assertJsonPath('data.requests.0.request_ref', $requestRef);

        [$role] = app(TenantContext::class)->run($tenant, function () use ($staff): array {
            $role = Role::firstOrCreate(['slug' => 'p7-mobile-appointments-'.$staff->id], ['name' => 'P7 mobile appointments test']);
            $staff->roles()->attach($role);
            foreach (['appointments.view', 'appointments.create', 'patients.view'] as $slug) {
                $permission = Permission::firstOrCreate(['slug' => $slug], ['name' => $slug]);
                $role->permissions()->syncWithoutDetaching([$permission->id]);
            }

            return [$role];
        });
        Sanctum::actingAs($staff);
        $this->withHeader('X-Tenant-Id', (string) $tenant->id)
            ->getJson('/api/patient-appointment-requests?status=pending')
            ->assertOk()->assertJsonPath('data.requests.0.request_ref', $requestRef);
        $this->withHeader('X-Tenant-Id', (string) $tenant->id)
            ->postJson("/api/patient-appointment-requests/$requestRef/review", ['decision' => 'approve'])
            ->assertOk()->assertJsonPath('data.request.status', 'approved');
        $this->assertDatabaseCount('appointment', 1);
    }

    public function test_cancellation_requests_respect_clinic_window_and_do_not_cancel_directly(): void
    {
        [$tenant, $patient, $token, $ref, $staff] = $this->patientSession();
        app(TenantContext::class)->run($tenant, fn () => app(PatientAppointmentService::class)->updatePolicy($tenant->id, [
            'self_service_enabled' => true, 'minimum_notice_hours' => 12, 'maximum_days_ahead' => 60,
            'cancellation_notice_hours' => 48, 'reschedule_notice_hours' => 24,
        ], $staff));
        $appointments = app(TenantContext::class)->run($tenant, function () use ($patient): array {
            return [
                Appointment::factory()->for($patient)->create(['appointment_date_time' => now()->addDay(), 'status' => 'scheduled']),
                Appointment::factory()->for($patient)->create(['appointment_date_time' => now()->addDays(5), 'status' => 'scheduled']),
            ];
        });

        $this->withToken($token)->postJson("/api/patient/v1/patients/$ref/appointment-requests", [
            'kind' => 'cancellation', 'appointment_id' => $appointments[0]->id,
        ])->assertUnprocessable();
        $this->withToken($token)->postJson("/api/patient/v1/patients/$ref/appointment-requests", [
            'kind' => 'cancellation', 'appointment_id' => $appointments[1]->id,
        ])->assertStatus(202)->assertJsonPath('data.request.status', 'pending');
        $status = app(TenantContext::class)->run($tenant, fn () => $appointments[1]->fresh()->status);
        $this->assertSame('scheduled', $status);
    }

    private function patientSession(?Tenant $tenant = null): array
    {
        $tenant ??= Tenant::factory()->create();
        $staff = User::factory()->forTenant($tenant)->create();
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
            'patient_principal_id' => $principal->id, 'relationship_type' => 'self', 'status' => 'active',
            'verification_method' => 'in_person', 'verified_by_user_id' => $staff->id, 'verified_at' => now(),
        ]));

        return [$tenant, $patient, app(PatientApiTokenService::class)->issue($principal, 'test-device')['plain_text_token'], $ref, $staff, $principal];
    }

    private function linkedPatient(Tenant $tenant): array
    {
        $staff = User::factory()->forTenant($tenant)->create();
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
            'patient_principal_id' => $principal->id, 'relationship_type' => 'self', 'status' => 'active',
            'verification_method' => 'in_person', 'verified_by_user_id' => $staff->id, 'verified_at' => now(),
        ]));

        return [$patient, $ref];
    }
}
