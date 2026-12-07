<?php

namespace Tests\Feature\Api;

use App\Models\Appointment;
use App\Models\Patient;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\User;
use App\Services\StaffNotificationInbox;
use App\Tenancy\TenantContext;
use Database\Seeders\PermissionSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class StaffNotificationApiTest extends TestCase
{
    use RefreshDatabase;

    private const PATH = '/api/staff-notifications';

    private const VIEW = 'staff_notifications.view';

    private const MARK_READ = 'staff_notifications.mark_read';

    private Tenant $clinic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clinic = Tenant::where('slug', Tenant::DEFAULT_SLUG)->sole();
    }

    public function test_feed_count_and_mutations_are_recipient_and_clinic_scoped(): void
    {
        $otherClinic = Tenant::factory()->create();
        $owner = User::factory()->create();
        $peer = User::factory()->create();
        $owner->tenants()->attach($otherClinic);
        $this->grant($this->clinic, $owner);
        $this->grant($this->clinic, $peer);
        $this->grant($otherClinic, $owner);
        $appointment = Appointment::factory()->create();
        $local = $this->record($this->clinic, $appointment, $owner, 'local');
        $peerRow = $this->record($this->clinic, $appointment, $peer, 'peer');
        $foreign = $this->inClinic($otherClinic, fn () => $this->record(
            $otherClinic, Appointment::factory()->create(), $owner, 'foreign'
        ));
        Sanctum::actingAs($owner);

        $this->getJson(self::PATH)->assertUnprocessable();
        $this->withHeader('X-Tenant-Id', (string) $this->clinic->id);
        $this->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $local->id);
        $this->getJson(self::PATH.'/unread-count')->assertOk()->assertJsonPath('data.unread_count', 1);
        $missing = $this->postJson(self::PATH.'/999999/read')->assertNotFound()->json();
        foreach ([$peerRow, $foreign] as $row) {
            $response = $this->postJson(self::PATH."/{$row->id}/read")->assertNotFound();
            $this->assertSame($missing['code'], $response->json('code'));
            $this->assertSame($missing['data'], $response->json('data'));
        }
        $this->postJson(self::PATH.'/read-all')->assertOk()->assertJsonPath('data.marked_count', 1);
        $this->assertDatabaseHas('staff_notifications', ['id' => $peerRow->id, 'read_at' => null]);
        $this->withHeader('X-Tenant-Id', (string) $otherClinic->id);
        $this->getJson(self::PATH.'?filter=unread')->assertOk()->assertJsonPath('data.0.id', $foreign->id);
        $owner->tenants()->detach($otherClinic);
        $this->getJson(self::PATH)->assertForbidden();
    }

    public function test_event_preferences_are_self_owned_audited_and_apply_to_future_in_app_alerts(): void
    {
        $owner = User::factory()->create();
        $this->grant($this->clinic, $owner);
        $appointment = Appointment::factory()->create();
        $existing = $this->record($this->clinic, $appointment, $owner, 'before-opt-out');
        Sanctum::actingAs($owner);
        $this->withHeader('X-Tenant-Id', (string) $this->clinic->id);

        $this->getJson(self::PATH.'/preferences')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(count(\App\Models\StaffNotification::ALL_TYPES), 'data.preferences')
            ->assertJsonPath('data.preferences.0.channel', 'in_app')->assertJsonPath('data.preferences.0.enabled', true);
        $path = self::PATH.'/preferences';
        $input = ['event' => 'appointment.activity', 'channel' => 'in_app', 'enabled' => false];
        $this->putJson($path, $input)->assertOk()->assertJsonPath('data.preference.enabled', false);
        $this->assertSame(1, DB::table('audit_logs')->where('resource_type', 'staff_notification_preferences')->where('action', 'disabled')->count());
        $this->assertNull($this->record($this->clinic, $appointment, $owner, 'after-opt-out'));
        $this->assertDatabaseHas('staff_notifications', ['id' => $existing->id, 'recipient_user_id' => $owner->id]);
        $this->assertDatabaseCount('staff_notifications', 1);

        $this->putJson($path, $input)->assertOk();
        $this->assertSame(1, DB::table('audit_logs')->where('resource_type', 'staff_notification_preferences')->where('action', 'disabled')->count());
        $this->putJson($path, ['event' => 'appointment.activity', 'channel' => 'in_app', 'enabled' => true])
            ->assertOk()->assertJsonPath('data.preference.enabled', true);
        $this->assertNotNull($this->record($this->clinic, $appointment, $owner, 'after-opt-in'));
        $this->assertDatabaseCount('staff_notifications', 2);

        $this->putJson($path, ['event' => 'appointment.activity', 'channel' => 'push', 'enabled' => false])->assertUnprocessable();
        $this->putJson($path, ['event' => 'unsupported.event', 'channel' => 'in_app', 'enabled' => false])->assertUnprocessable();
        $this->assertDatabaseCount('staff_notification_preferences', 1);
    }

    public function test_preferences_are_tenant_scoped_and_require_the_exact_inbox_view_grant(): void
    {
        $otherClinic = Tenant::factory()->create();
        $owner = User::factory()->create();
        $owner->tenants()->attach($otherClinic);
        $this->grant($this->clinic, $owner);
        $this->grant($otherClinic, $owner);
        Sanctum::actingAs($owner);
        $path = self::PATH.'/preferences';

        $this->withHeader('X-Tenant-Id', (string) $this->clinic->id)
            ->putJson($path, ['event' => 'appointment.activity', 'channel' => 'in_app', 'enabled' => false])->assertOk();
        $this->withHeader('X-Tenant-Id', (string) $otherClinic->id)
            ->getJson($path)->assertOk()->assertJsonPath('data.preferences.0.enabled', true);
        $this->assertDatabaseCount('staff_notification_preferences', 1);

        $outsider = User::factory()->create();
        Sanctum::actingAs($outsider);
        $this->withHeader('X-Tenant-Id', (string) $this->clinic->id)->getJson($path)->assertForbidden();
        $this->withHeader('X-Tenant-Id', (string) $this->clinic->id)
            ->putJson($path, ['event' => 'appointment.activity', 'channel' => 'in_app', 'enabled' => false])->assertForbidden();
        $this->assertDatabaseCount('staff_notification_preferences', 1);
    }

    public function test_permissions_are_exact_and_view_is_required_for_every_operation(): void
    {
        $this->getJson(self::PATH)->assertUnauthorized();
        $owner = User::factory()->create();
        $row = $this->record($this->clinic, Appointment::factory()->create(), $owner);
        $role = $this->grant($this->clinic, $owner, ['*', 'staff_notifications.*', self::MARK_READ, 'appointments.view'], 'admin');
        Sanctum::actingAs($owner);

        $this->getJson(self::PATH)->assertForbidden();
        $this->getJson(self::PATH.'/unread-count')->assertForbidden();
        $this->postJson(self::PATH."/{$row->id}/read")->assertForbidden();
        $this->postJson(self::PATH.'/read-all')->assertForbidden();

        $this->setPermissions($role, [self::VIEW, 'staff_notifications.*', '*.mark_read', 'appointments.view']);
        $this->getJson(self::PATH)->assertOk()->assertJsonCount(1, 'data');
        $this->postJson(self::PATH."/{$row->id}/read")->assertForbidden();
        $this->postJson(self::PATH.'/read-all')->assertForbidden();
        $this->assertDatabaseHas('staff_notifications', ['id' => $row->id, 'read_at' => null]);
    }

    public function test_live_source_access_applies_before_pagination_count_and_every_read(): void
    {
        $owner = User::factory()->create();
        $role = $this->grant($this->clinic, $owner);
        $appointment = Appointment::factory()->create();
        $mine = $this->record($this->clinic, $appointment, $owner);
        $reassigned = Appointment::factory()->create();
        $oldPatient = $this->record($this->clinic, $reassigned, $owner);
        $reassigned->update(['patient_id' => Patient::factory()->create()->id]);
        $deleted = Appointment::factory()->create();
        $deletedRow = $this->record($this->clinic, $deleted, $owner);
        $deleted->delete();
        Sanctum::actingAs($owner);

        $this->getJson('/api/appointments/'.$appointment->id)->assertOk();
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $mine->id);
        foreach ([$oldPatient, $deletedRow] as $hidden) {
            $this->postJson(self::PATH."/{$hidden->id}/read")->assertNotFound();
        }
        $this->getJson(self::PATH.'/unread-count')->assertOk()->assertJsonPath('data.unread_count', 1);

        $this->setPermissions($role, [self::VIEW, self::MARK_READ]);
        $this->getJson('/api/appointments/'.$appointment->id)->assertForbidden();
        $this->getJson(self::PATH)->assertOk()->assertJsonPath('meta.pagination.total', 0);
        $this->getJson(self::PATH.'/unread-count')->assertOk()->assertJsonPath('data.unread_count', 0);
        $this->postJson(self::PATH."/{$mine->id}/read")->assertNotFound();
        $this->postJson(self::PATH.'/read-all')->assertOk()->assertJsonPath('data.marked_count', 0)->assertJsonPath('data.unread_count', 0);
        $this->assertDatabaseHas('staff_notifications', ['id' => $mine->id, 'read_at' => null]);
    }

    public function test_api_payloads_pagination_replay_and_audit_are_consistent(): void
    {
        $this->freezeSecond();
        $owner = User::factory()->create();
        $this->grant($this->clinic, $owner);
        $appointment = Appointment::factory()->create(['description' => 'private appointment details']);
        $older = $this->record($this->clinic, $appointment, $owner, 'first');
        $newer = $this->record($this->clinic, $appointment, $owner, 'second');
        $this->assertSame($newer->id, $this->record($this->clinic, $appointment, $owner, 'second')->id);
        Sanctum::actingAs($owner);

        $this->getJson(self::PATH.'?filter=all&per_page=1&page=1')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('meta.pagination.total', 2)->assertJsonPath('meta.pagination.hasMorePages', true)
            ->assertJsonPath('data.0', [
                'id' => $newer->id, 'type' => 'appointment.activity',
                'target' => ['kind' => 'appointment', 'id' => $appointment->id],
                'created_at' => now()->toISOString(), 'read_at' => null,
            ]);
        $this->getJson(self::PATH.'?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.id', $older->id);
        $this->getJson(self::PATH.'?per_page=50')->assertOk();
        $this->getJson(self::PATH.'?per_page=51')->assertUnprocessable();
        $this->getJson(self::PATH.'?filter=invalid')->assertUnprocessable();
        $this->postJson(self::PATH.'/9999999999999999999/read')->assertNotFound();
        $this->postJson(self::PATH."/{$newer->id}/read", ['read_at' => now()])->assertUnprocessable();
        $this->getJson('/api/appointments/'.$appointment->id)->assertOk();
        $this->getJson(self::PATH.'/unread-count')->assertOk()->assertJsonPath('data.unread_count', 2);

        $read = $this->postJson(self::PATH."/{$newer->id}/read")->assertOk()->json('data.read_at');
        $this->travel(1)->minute();
        $this->postJson(self::PATH."/{$newer->id}/read")->assertOk()->assertJsonPath('data.read_at', $read);
        $this->getJson(self::PATH.'?filter=unread')->assertOk()
            ->assertJsonPath('meta.pagination.total', 1)->assertJsonPath('data.0.id', $older->id);
        $this->getJson(self::PATH.'/unread-count')->assertOk()->assertJsonPath('data.unread_count', 1);
        $this->postJson(self::PATH.'/read-all')->assertOk()->assertJsonPath('data.marked_count', 1)->assertJsonPath('data.unread_count', 0);
        $this->postJson(self::PATH.'/read-all')->assertOk()->assertJsonPath('data.marked_count', 0)->assertJsonPath('data.unread_count', 0);
        $this->getJson(self::PATH.'?filter=unread')->assertOk()->assertJsonPath('meta.pagination.total', 0);
        $this->assertSame(2, DB::table('audit_logs')->where('resource_type', 'staff_notifications')->where('action', 'created')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('resource_type', 'staff_notifications')->where('action', 'read')->count());
        $this->assertSame(1, DB::table('audit_logs')->where('resource_type', 'staff_notifications')->where('action', 'read_all')->count());
        $this->assertDatabaseCount('clinic_notifications', 0);
        $this->assertDatabaseCount('notification_deliveries', 0);
    }

    public function test_database_guards_tenant_recipient_source_occurrence_and_read_state(): void
    {
        $owner = User::factory()->create();
        $otherClinic = Tenant::factory()->create();
        $foreignUser = $this->inClinic($otherClinic, fn () => User::factory()->create());
        $foreign = $this->inClinic($otherClinic, fn () => Appointment::factory()->create());
        $appointment = Appointment::factory()->create();
        $row = $this->record($this->clinic, $appointment, $owner);
        $original = collect($row->getAttributes())->except('id')->all();

        foreach ([
            ['recipient_user_id' => $foreignUser->id],
            ['appointment_id' => $foreign->id, 'patient_id' => $foreign->patient_id],
            ['patient_id' => Patient::factory()->create()->id],
            ['type' => 'task.activity'],
            ['read_at' => now()],
            [],
        ] as $changes) {
            $this->rejectWrite(fn () => DB::table('staff_notifications')->insert(array_replace($original, $changes)));
        }
        $this->rejectWrite(fn () => DB::table('staff_notifications')->where('id', $row->id)->update(['tenant_id' => $otherClinic->id]));
        $this->rejectWrite(fn () => DB::table('staff_notifications')->where('id', $row->id)->update(['appointment_id' => $foreign->id]));
        DB::table('staff_notifications')->where('id', $row->id)->update(['read_at' => now()]);
        $this->rejectWrite(fn () => DB::table('staff_notifications')->where('id', $row->id)->update(['read_at' => null]));
    }

    public function test_permission_catalog_does_not_auto_grant_and_membership_removal_preserves_history(): void
    {
        $admin = User::factory()->create();
        $adminRole = $this->grant($this->clinic, $admin, [], 'admin');
        $this->seed(PermissionSeeder::class);
        $this->assertDatabaseHas('permissions', ['slug' => self::VIEW]);
        $this->assertDatabaseHas('permissions', ['slug' => self::MARK_READ]);
        $this->assertNotContains(self::VIEW, $adminRole->permissions()->pluck('slug')->all());
        $this->assertNotContains(self::MARK_READ, $adminRole->permissions()->pluck('slug')->all());

        $owner = User::factory()->create();
        $this->grant($this->clinic, $owner);
        $row = $this->record($this->clinic, Appointment::factory()->create(), $owner);
        Sanctum::actingAs($admin);
        $this->deleteJson('/api/users/'.$owner->id)->assertOk();
        $this->assertDatabaseHas('staff_notifications', ['id' => $row->id, 'recipient_user_id' => $owner->id]);
        $this->assertDatabaseHas('users', ['id' => $owner->id]);
        Sanctum::actingAs($owner);
        $this->getJson(self::PATH)->assertForbidden();
    }

    private function grant(Tenant $clinic, User $user, array $permissions = [self::VIEW, self::MARK_READ, 'appointments.view'], ?string $slug = null): Role
    {
        return $this->inClinic($clinic, function () use ($user, $permissions, $slug) {
            $slug ??= 'notification-staff-'.$user->id;
            $role = Role::create(['name' => $slug, 'slug' => $slug]);
            $user->roles()->attach($role);
            $this->setPermissions($role, $permissions);

            return $role;
        });
    }

    private function setPermissions(Role $role, array $slugs): void
    {
        $role->permissions()->sync(array_map(fn ($slug) => Permission::firstOrCreate(['slug' => $slug], ['name' => $slug])->id, $slugs));
    }

    private function record(Tenant $clinic, Appointment $appointment, User $user, string $key = 'fixture')
    {
        return $this->inClinic($clinic, fn () => app(StaffNotificationInbox::class)->recordAppointment($appointment->id, $user->id, $key));
    }

    private function inClinic(Tenant $clinic, \Closure $callback): mixed
    {
        return app(TenantContext::class)->run($clinic, $callback);
    }

    private function rejectWrite(\Closure $write): void
    {
        try {
            DB::transaction($write);
            $this->fail('The database accepted an invalid notification write.');
        } catch (QueryException $exception) {
            $this->assertContains($exception->errorInfo[0], ['23505', '23514']);
        }
    }
}
