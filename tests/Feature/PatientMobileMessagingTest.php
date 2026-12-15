<?php

namespace Tests\Feature;

use App\Models\ConversationMessage;
use App\Models\ConversationParticipant;
use App\Models\ConversationThread;
use App\Models\Patient;
use App\Models\PatientDevice;
use App\Models\PatientDeviceSubscription;
use App\Models\PatientPrincipal;
use App\Models\PatientPrincipalLink;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PatientApiTokenService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Database\QueryException;
use Tests\TestCase;

class PatientMobileMessagingTest extends TestCase
{
    use RefreshDatabase;

    public function test_patient_can_read_only_their_clinic_threads_and_send_idempotent_messages(): void
    {
        [$tenant, $patient, $principal, $token, $ref, $link, $staff, $thread, $patientParticipant] = $this->patientSession();
        $other = $this->patientSession($tenant);
        $staffMessage = app(TenantContext::class)->run($tenant, function () use ($thread, $staff, $patientParticipant): ConversationMessage {
            $staffParticipant = $thread->participants()->where('user_id', $staff->id)->firstOrFail();

            return ConversationMessage::create([
                'thread_id' => $thread->id, 'sender_id' => $staffParticipant->id, 'actor_id' => $staff->id,
                'recipient_ids' => [$patientParticipant->id], 'body' => 'Clinic message without private push preview.',
                'kind' => 'message', 'channel' => 'in_app', 'delivery_state' => 'awaiting_portal',
                'idempotency_key' => 'staff-msg-'.$thread->id, 'payload_hash' => hash('sha256', 'staff-message'),
                'audit_metadata' => [], 'created_at' => now('UTC'),
            ]);
        });

        $this->withToken($token)->getJson("/api/patient/v1/patients/$ref/conversations")
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(1, 'data.threads')->assertJsonPath('data.threads.0.thread_id', $thread->id)
            ->assertJsonMissingPath('data.threads.0.patient_id')->assertJsonMissingPath('data.threads.0.created_by');
        $this->withToken($token)->getJson("/api/patient/v1/patients/$ref/conversations/{$thread->id}/messages")
            ->assertOk()->assertJsonPath('data.messages.0.message_id', $staffMessage->id)
            ->assertJsonPath('data.messages.0.from', 'clinic')
            ->assertJsonPath('data.messages.0.body', 'Clinic message without private push preview.')
            ->assertJsonMissingPath('data.messages.0.actor_id')->assertJsonMissingPath('data.messages.0.recipient_ids');

        $this->withToken($other[3])->getJson("/api/patient/v1/patients/{$other[4]}/conversations/{$thread->id}")->assertNotFound();
        $payload = ['body' => 'Please call me about my appointment.', 'idempotency_key' => 'patient-message-01'];
        $response = $this->withToken($token)->postJson("/api/patient/v1/patients/$ref/conversations/{$thread->id}/messages", $payload)
            ->assertCreated()->assertJsonPath('data.message.from', 'you')->assertJsonPath('data.message.body', $payload['body'])
            ->assertJsonMissingPath('data.message.sender_principal_id');
        $this->withToken($token)->postJson("/api/patient/v1/patients/$ref/conversations/{$thread->id}/messages", $payload)
            ->assertOk()->assertJsonPath('data.message.message_id', $response->json('data.message.message_id'));
        $this->assertDatabaseHas('conversation_messages', [
            'id' => $response->json('data.message.message_id'), 'tenant_id' => $tenant->id,
            'sender_principal_id' => $principal->id, 'sender_principal_link_id' => $link->id,
            'actor_id' => null, 'sender_id' => $patientParticipant->id,
        ]);
        $this->assertDatabaseCount('conversation_messages', 2);
    }

    public function test_push_token_is_encrypted_scoped_to_one_patient_relationship_and_revocable(): void
    {
        [$tenant, , , $token, $ref] = $this->patientSession();
        $pushToken = 'ExpoPushToken[Abcdefghijklmnop12345678]';
        $path = "/api/patient/v1/patients/$ref/devices";

        $this->withToken($token)->postJson($path, [
            'token' => $pushToken, 'platform' => 'ios', 'push_enabled' => true,
            'event_scope' => 'conversation.message_received', 'opt_in_version' => 'patient-message-push-v1', 'acknowledged' => true,
        ])->assertCreated()->assertJsonPath('data.device.push_status', 'opted_in_delivery_deferred')
            ->assertJsonPath('data.device.delivery_enabled', false)->assertJsonMissing(['token' => $pushToken]);

        $device = PatientDevice::query()->firstOrFail();
        $this->assertNotSame($pushToken, $device->token_encrypted);
        $this->assertSame($pushToken, Crypt::decryptString($device->token_encrypted));
        $this->assertDatabaseHas('patient_device_subscriptions', [
            'patient_device_id' => $device->id, 'tenant_id' => $tenant->id,
            'event_key' => 'conversation.message_received', 'opt_in_version' => 'patient-message-push-v1',
        ]);

        $this->withToken($token)->deleteJson("$path/{$device->public_id}")
            ->assertOk()->assertJsonPath('data.push_status', 'revoked')
            ->assertJsonPath('data.delivery_enabled', false);
        $subscription = PatientDeviceSubscription::withoutGlobalScope('tenant')->where('tenant_id', $tenant->id)->firstOrFail();
        $this->assertNotNull($subscription->revoked_at);
        $this->assertSame('revoked', $device->fresh()->status);

        try {
            DB::transaction(fn () => DB::table('patient_device_subscriptions')->where('id', $subscription->id)
                ->update(['event_key' => 'staff.internal', 'revoked_at' => null]));
            $this->fail('The database must reject subscriptions outside the patient message event scope.');
        } catch (QueryException) {
            $this->assertTrue(true);
        }
    }

    public function test_guardian_can_use_dependent_thread_only_while_verified_authority_is_active(): void
    {
        [$tenant, $patient, $principal, $token, $ref, $link, , $thread] = $this->patientSession(relationship: 'guardian');
        $this->withToken($token)->getJson("/api/patient/v1/patients/$ref/conversations/{$thread->id}")
            ->assertOk()->assertJsonPath('data.thread.thread_id', $thread->id);
        app(TenantContext::class)->run($tenant, fn () => PatientPrincipalLink::query()->whereKey($link->id)->update([
            'status' => 'revoked', 'revoked_at' => now('UTC'), 'revoked_by_user_id' => $link->verified_by_user_id,
            'revocation_reason' => 'clinic_revoked',
        ]));
        $this->withToken($token)->getJson("/api/patient/v1/patients/$ref/conversations/{$thread->id}")->assertUnauthorized();
    }

    private function patientSession(?Tenant $tenant = null, string $relationship = 'self'): array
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
        $ref = (string) Str::uuid();
        $link = app(TenantContext::class)->run($tenant, fn () => PatientPrincipalLink::create([
            'public_id' => $ref, 'tenant_id' => $tenant->id, 'patient_id' => $patient->id,
            'patient_principal_id' => $principal->id, 'relationship_type' => $relationship, 'status' => 'active',
            'verification_method' => 'in_person', 'verified_by_user_id' => $staff->id, 'verified_at' => now(),
            ...($relationship === 'guardian' ? [
                'authority_type' => 'legal_guardian', 'authority_reference' => 'AUTH-TEST',
                'authority_verification_method' => 'document_review', 'authority_verified_by_user_id' => $staff->id,
                'authority_verified_at' => now(),
            ] : []),
        ]));
        $role = app(TenantContext::class)->run($tenant, function () use ($staff): Role {
            $role = Role::firstOrCreate(['slug' => 'p7-mobile-messaging-'.$staff->id], ['name' => 'P7 mobile messaging test']);
            $staff->roles()->attach($role);
            foreach (['messaging.patient.view', 'messaging.patient.send'] as $slug) {
                $permission = Permission::firstOrCreate(['slug' => $slug], ['name' => $slug]);
                $role->permissions()->syncWithoutDetaching([$permission->id]);
            }

            return $role;
        });
        $token = app(PatientApiTokenService::class)->issue($principal, 'test-device')['plain_text_token'];
        [$thread, $patientParticipant] = app(TenantContext::class)->run($tenant, function () use ($tenant, $patient, $staff): array {
            $thread = ConversationThread::create([
                'patient_id' => $patient->id, 'created_by' => $staff->id, 'subject' => 'Appointment follow-up', 'use_case' => 'appointments',
            ]);
            $thread->participants()->create(['user_id' => $staff->id]);
            $patientParticipant = $thread->participants()->create(['patient_id' => $patient->id]);
            app(\App\Services\CommunicationGovernanceService::class)->state($thread);

            return [$thread->refresh(), $patientParticipant];
        });

        return [$tenant, $patient, $principal, $token, $ref, $link, $staff, $thread, $patientParticipant];
    }
}
