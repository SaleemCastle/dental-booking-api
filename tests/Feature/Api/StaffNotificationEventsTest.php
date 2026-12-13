<?php

namespace Tests\Feature\Api;

use App\Models\ConversationMessage;
use App\Models\ConversationThread;
use App\Models\Dentist;
use App\Models\MessagingUserPermission;
use App\Models\Patient;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StaffNotification;
use App\Models\Task;
use App\Models\Tenant;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\MessagingService;
use App\Services\StaffNotificationInbox;
use App\Services\TaskWorkflow;
use App\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Mockery;
use RuntimeException;
use Tests\Concerns\CommunicationConsentFixtures;
use Tests\TestCase;

class StaffNotificationEventsTest extends TestCase
{
    use CommunicationConsentFixtures, RefreshDatabase;

    private const INBOX = '/api/staff-notifications';

    private const INBOX_GRANTS = ['staff_notifications.view', 'staff_notifications.mark_read'];

    private Tenant $clinic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clinic = Tenant::where('slug', Tenant::DEFAULT_SLUG)->sole();
    }

    public function test_appointment_creation_notifies_only_eligible_staff_and_excludes_the_creator(): void
    {
        $actor = $this->staff(['appointments.create', 'appointments.view', 'patients.view', ...self::INBOX_GRANTS]);
        $recipient = $this->staff(['appointments.view', 'patients.view', ...self::INBOX_GRANTS]);
        $withoutAppointmentView = $this->staff(['patients.view', ...self::INBOX_GRANTS]);
        $withoutPatientView = $this->staff(['appointments.view', ...self::INBOX_GRANTS]);
        $withoutInboxAccess = $this->staff(['appointments.view', 'patients.view']);
        $patient = Patient::factory()->create();
        $dentist = Dentist::factory()->create();

        Sanctum::actingAs($actor);
        $appointmentId = $this->postJson('/api/appointments', [
            'patient_id' => $patient->id,
            'dentist_id' => $dentist->id,
            'appointment_date_time' => now()->addDays(2)->setTime(10, 0)->toDateTimeString(),
            'appointment_type' => 'P6 notification visit',
            'description' => 'Synthetic appointment event coverage.',
        ])->assertCreated()->json('data.appointment.id');

        $this->assertDatabaseCount('staff_notifications', 1);
        Sanctum::actingAs($recipient);
        $this->getJson(self::INBOX)->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.type', StaffNotification::APPOINTMENT_ACTIVITY)
            ->assertJsonPath('data.0.target', ['kind' => 'appointment', 'id' => $appointmentId]);

        Sanctum::actingAs($actor);
        $this->getJson(self::INBOX)->assertOk()->assertJsonCount(0, 'data');
        Sanctum::actingAs($withoutAppointmentView);
        $this->getJson(self::INBOX)->assertOk()->assertJsonCount(0, 'data');
        Sanctum::actingAs($withoutPatientView);
        $this->getJson(self::INBOX)->assertOk()->assertJsonCount(0, 'data');
        Sanctum::actingAs($withoutInboxAccess);
        $this->getJson(self::INBOX)->assertForbidden();
    }

    public function test_internal_messages_only_notify_authorized_staff_recipients_and_replays_are_deduplicated(): void
    {
        $actor = $this->staff(['messaging.internal.send', 'messaging.internal.view', ...self::INBOX_GRANTS], 'admin');
        $recipient = $this->staff(['messaging.internal.view', ...self::INBOX_GRANTS]);
        $legacyRecipient = $this->staff(['messaging.internal.receive', ...self::INBOX_GRANTS]);
        $noInbox = $this->staff(['messaging.internal.view']);
        $nonParticipant = $this->staff(['messaging.internal.view', ...self::INBOX_GRANTS]);
        Sanctum::actingAs($actor);
        $thread = $this->postJson('/api/conversation-threads', [
            'subject' => 'Private thread subject',
            'user_ids' => [$recipient->id, $legacyRecipient->id, $noInbox->id],
        ])->assertCreated()->json('data.thread.id');
        $payload = ['idempotency_key' => 'm2-internal-1', 'body' => 'Private staff message body'];
        $messageId = $this->postJson("/api/conversation-threads/$thread/messages", $payload)->assertCreated()->json('data.message.id');
        $this->postJson("/api/conversation-threads/$thread/messages", $payload)->assertOk();
        $this->postJson("/api/conversation-threads/$thread/messages", [
            'idempotency_key' => 'm2-correction', 'body' => 'Private correction body', 'kind' => 'correction', 'supersedes_id' => $messageId,
            'reason' => 'Correction',
        ])->assertCreated();
        $this->within(fn () => app(StaffNotificationInbox::class)->recordInternalMessage(
            ConversationThread::findOrFail($thread), ConversationMessage::findOrFail($messageId)
        ));

        $this->assertDatabaseCount('staff_notifications', 2);
        $this->assertSame(2, $this->creationAudits());
        $this->getJson(self::INBOX)->assertOk()->assertJsonCount(0, 'data');
        Sanctum::actingAs($nonParticipant);
        $this->getJson(self::INBOX)->assertOk()->assertJsonCount(0, 'data');
        Sanctum::actingAs($recipient);
        $response = $this->getJson(self::INBOX)->assertOk()->assertJsonPath('data.0.type', 'message.received')
            ->assertJsonPath('data.0.target', ['kind' => 'conversation_thread', 'id' => $thread])
            ->assertDontSee('Private thread subject')->assertDontSee('Private staff message body')->assertDontSee('Private correction body');
        $notificationId = $response->json('data.0.id');
        $this->assertSame(['id', 'type', 'target', 'created_at', 'read_at'], array_keys($response->json('data.0')));
        Sanctum::actingAs($legacyRecipient);
        $this->getJson(self::INBOX.'/unread-count')->assertOk()->assertJsonPath('data.unread_count', 1);

        Sanctum::actingAs($recipient);
        MessagingUserPermission::create(['user_id' => $recipient->id, 'internal_view' => false]);
        $this->assertHidden($notificationId);
        $this->getJson("/api/conversation-threads/$thread")->assertNotFound();
        $this->assertDatabaseHas('staff_notifications', ['id' => $notificationId, 'read_at' => null, 'event_key' => 'message:'.$messageId]);
        $this->assertDatabaseCount('notification_deliveries', 0);
    }

    public function test_patient_messaging_and_admin_recipient_boundaries_stay_in_force(): void
    {
        $actor = $this->staff(['messaging.patient.send', 'messaging.patient.view', 'messaging.internal.send', 'messaging.internal.view']);
        $staff = $this->staff(['messaging.patient.view', ...self::INBOX_GRANTS]);
        $admin = $this->staff(['messaging.internal.view', 'messaging.patient.view', ...self::INBOX_GRANTS], 'admin');
        $patient = Patient::factory()->create();
        $this->grantCommunicationConsent($patient, $actor, 'in_app');
        Sanctum::actingAs($actor);
        $this->postJson('/api/conversation-threads', ['subject' => 'Internal', 'user_ids' => [$admin->id]])->assertForbidden();
        $this->postJson('/api/conversation-threads', [
            'subject' => 'Care', 'use_case' => 'care', 'patient_id' => $patient->id, 'user_ids' => [$admin->id],
        ])->assertForbidden();
        $thread = $this->postJson('/api/conversation-threads', [
            'subject' => 'Care', 'use_case' => 'care', 'patient_id' => $patient->id, 'user_ids' => [$staff->id],
        ])->assertCreated()->json('data.thread.id');
        $payload = ['idempotency_key' => 'm2-patient', 'body' => 'Private patient message'];
        $token = $this->postJson("/api/conversation-threads/$thread/confirmations", $payload)->assertCreated()->json('data.confirmation_token');
        $this->postJson("/api/conversation-threads/$thread/messages", [
            ...$payload, 'confirmation_token' => $token, 'send_confirmed' => true, 'consent_acknowledged' => true,
        ])->assertCreated()->assertJsonPath('data.message.delivery_state', 'awaiting_portal');
        $this->assertDatabaseCount('staff_notifications', 0);
        $this->assertDatabaseCount('notification_deliveries', 0);
    }

    public function test_task_events_use_stable_revisions_and_hide_prior_assignments(): void
    {
        $actor = $this->staff(['tasks.create', 'tasks.update', ...self::INBOX_GRANTS]);
        $first = $this->staff(['tasks.view', ...self::INBOX_GRANTS]);
        $second = $this->staff(['tasks.view', ...self::INBOX_GRANTS]);
        Sanctum::actingAs($actor);
        $taskId = $this->postJson('/api/tasks', $this->taskData($first))->assertCreated()->json('data.task.id');
        $due = now()->addDays(5)->toDateString();
        $changed = ['due_date' => $due];
        $this->patchJson("/api/tasks/$taskId", $changed)->assertOk();
        $this->patchJson("/api/tasks/$taskId", $changed)->assertOk();
        $this->patchJson("/api/tasks/$taskId", ['description' => 'Another private task detail'])->assertOk();
        $this->within(fn () => app(StaffNotificationInbox::class)->recordTaskChange(
            Task::findOrFail($taskId), $first, $actor, StaffNotification::TASK_DUE_DATE_CHANGED
        ));
        Sanctum::actingAs($first);
        $response = $this->getJson(self::INBOX)->assertOk()->assertJsonPath('meta.pagination.total', 2)
            ->assertJsonPath('data.0.type', 'task.due_date_changed')->assertJsonPath('data.1.type', 'task.assigned')
            ->assertJsonPath('data.1.target', ['kind' => 'task', 'id' => $taskId])->assertDontSee('private task');
        $oldId = $response->json('data.1.id');

        Sanctum::actingAs($actor);
        $this->patchJson("/api/tasks/$taskId", ['assignee_id' => $second->id, 'due_date' => now()->addDays(6)->toDateString()])->assertOk();
        Sanctum::actingAs($first);
        $this->assertHidden($oldId);
        Sanctum::actingAs($second);
        $this->getJson(self::INBOX)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.type', 'task.reassigned');

        Sanctum::actingAs($actor);
        $this->patchJson("/api/tasks/$taskId", ['assignee_id' => $first->id, 'due_date' => $due])->assertOk();
        $this->patchJson("/api/tasks/$taskId", ['status' => 'completed', 'due_date' => now()->addDays(7)->toDateString()])->assertOk();
        $this->postJson('/api/tasks', $this->taskData($actor))->assertCreated();
        Sanctum::actingAs($first);
        $this->postJson(self::INBOX."/$oldId/read")->assertNotFound();
        $this->getJson(self::INBOX)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.type', 'task.reassigned');
        $keys = StaffNotification::where('task_id', $taskId)->orderBy('id')->pluck('event_key')->all();
        $this->assertSame(['task:1', 'task:2', 'task:3', 'task:4'], $keys);
        $this->assertSame(4, $this->creationAudits());
        $this->assertDatabaseCount('clinic_notifications', 0);
    }

    public function test_task_recipient_requires_current_clinic_and_exact_source_permissions(): void
    {
        $actor = $this->staff(['tasks.create', 'tasks.update']);
        $recipient = $this->staff(['tasks.view', 'patients.view', ...self::INBOX_GRANTS]);
        $ungranted = $this->staff(['tasks.*', ...self::INBOX_GRANTS]);
        $foreignClinic = Tenant::factory()->create();
        $foreign = app(TenantContext::class)->run($foreignClinic, fn () => $this->staff(['tasks.view', ...self::INBOX_GRANTS]));
        Sanctum::actingAs($actor);
        $this->postJson('/api/tasks', $this->taskData($foreign))->assertUnprocessable();
        $this->postJson('/api/tasks', $this->taskData($ungranted))->assertCreated();
        $this->assertDatabaseCount('staff_notifications', 0);
        $taskId = $this->postJson('/api/tasks', [
            ...$this->taskData($recipient), 'patient_id' => Patient::factory()->create()->id,
        ])->assertCreated()->json('data.task.id');
        $row = StaffNotification::where('task_id', $taskId)->sole();
        // A same-clinic user cannot be substituted as recipient by writing raw ledger rows.
        try {
            DB::transaction(fn () => DB::table('staff_notifications')->insert([
                ...collect($row->getAttributes())->except('id')->all(), 'recipient_user_id' => $ungranted->id,
            ]));
            $this->fail('The database accepted a substituted task recipient.');
        } catch (QueryException $exception) {
            $this->assertSame('23514', $exception->errorInfo[0]);
        }

        Sanctum::actingAs($recipient);
        $this->getJson(self::INBOX.'/unread-count')->assertOk()->assertJsonPath('data.unread_count', 1);
        $role = $recipient->roles()->sole();
        $role->permissions()->detach(Permission::where('slug', 'patients.view')->sole());
        $this->assertHidden($row->id);
        Task::findOrFail($taskId)->delete();
        $recipient->tenants()->detach($this->clinic);
        $this->getJson(self::INBOX)->assertForbidden();
    }

    public function test_notification_audit_failure_rolls_back_message_task_and_inbox(): void
    {
        $actor = $this->staff(['messaging.internal.view', 'messaging.internal.send', 'tasks.create']);
        $recipient = $this->staff(['messaging.internal.view', 'tasks.view', ...self::INBOX_GRANTS]);
        $thread = $this->within(fn () => app(MessagingService::class)->create($actor, ['subject' => 'Internal', 'user_ids' => [$recipient->id]]));
        $audit = Mockery::mock(AuditLogService::class)->makePartial();
        $audit->shouldReceive('record')->with('created', 'staff_notifications', Mockery::type('int'), $actor->id)
            ->twice()->andThrow(new RuntimeException('Injected notification audit failure'));
        $this->app->instance(AuditLogService::class, $audit);

        foreach ([
            fn () => app(MessagingService::class)->send($actor, $thread->id, ['body' => 'Private', 'idempotency_key' => 'rollback']),
            fn () => app(TaskWorkflow::class)->create($this->taskData($recipient), $actor),
        ] as $write) {
            try {
                $this->within($write);
                $this->fail('Expected the notification audit write to fail.');
            } catch (RuntimeException $exception) {
                $this->assertSame('Injected notification audit failure', $exception->getMessage());
            }
        }
        $this->assertDatabaseCount('conversation_messages', 0);
        $this->assertDatabaseCount('tasks', 0);
        $this->assertDatabaseCount('staff_notifications', 0);
        $this->assertSame(0, $this->creationAudits());
        $this->assertDatabaseMissing('audit_logs', ['resource_type' => 'conversation_messages', 'action' => 'sent']);
    }

    private function staff(array $slugs, ?string $roleSlug = null): User
    {
        $user = User::factory()->create();
        $roleSlug ??= 'staff-'.$user->id;
        $role = Role::create(['slug' => $roleSlug, 'name' => $roleSlug]);
        $user->roles()->attach($role);
        foreach ($slugs as $slug) {
            $role->permissions()->attach(Permission::firstOrCreate(['slug' => $slug], ['name' => $slug]));
        }

        return $user;
    }

    private function within(\Closure $callback): mixed
    {
        return app(TenantContext::class)->run($this->clinic, $callback);
    }

    private function taskData(User $assignee): array
    {
        return ['assignee_id' => $assignee->id, 'due_date' => now()->addDays(2)->toDateString(), 'description' => 'Original private task detail'];
    }

    private function assertHidden(int $notificationId): void
    {
        $this->getJson(self::INBOX)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson(self::INBOX.'/unread-count')->assertOk()->assertJsonPath('data.unread_count', 0);
        $this->postJson(self::INBOX."/$notificationId/read")->assertNotFound();
        $this->postJson(self::INBOX.'/read-all')->assertOk()->assertJsonPath('data.marked_count', 0);
    }

    private function creationAudits(): int
    {
        return DB::table('audit_logs')->where('resource_type', 'staff_notifications')->where('action', 'created')->count();
    }
}
