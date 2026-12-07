<?php

namespace Tests\Feature;

use App\Models\Appointment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\StaffNotification;
use App\Models\Tenant;
use App\Models\User;
use App\Services\StaffNotificationInbox;
use App\Services\InventoryWorkflow;
use App\Services\TaskWorkflow;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class StaffNotificationConcurrencyTest extends TestCase
{
    public function test_concurrent_low_stock_threshold_reconciliation_creates_one_alert(): void
    {
        if (DB::getDriverName() !== 'pgsql') $this->markTestSkipped('Operational alert locking is verified on PostgreSQL.');
        $connection = config('database.default');
        $schema = 'operational_alert_'.bin2hex(random_bytes(8));
        $configKey = "database.connections.$connection.search_path";
        $originalSearchPath = config($configKey);
        DB::statement('CREATE SCHEMA '.$schema);
        config([$configKey => $schema]);
        DB::purge($connection);
        try {
            $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
            $clinic = Tenant::where('slug', Tenant::DEFAULT_SLUG)->sole();
            app(TenantContext::class)->run($clinic, function () use ($schema, $clinic) {
                $owner = User::factory()->create();
                $role = Role::create(['name' => 'Inventory threshold', 'slug' => 'inventory-threshold']);
                $owner->roles()->attach($role);
                foreach (['inventory.manage_catalog', 'inventory_reports.view', 'staff_notifications.view'] as $slug) {
                    $role->permissions()->attach(Permission::create(['slug' => $slug, 'name' => $slug]));
                }
                $token = $owner->createToken('threshold concurrency')->plainTextToken;
                $itemId = DB::table('inventory_items')->insertGetId([
                    'tenant_id' => $clinic->id, 'sku' => 'THRESHOLD', 'name' => 'Threshold item', 'base_unit' => 'each',
                ]);
                DB::beginTransaction();
                app(InventoryWorkflow::class)->setLowStockThreshold($itemId, ['threshold' => '0'], $owner);
                $request = $this->startRequest($schema, $clinic->id, $token, "/api/inventory/items/$itemId/low-stock-threshold", 'PATCH', ['threshold' => '0']);
                try {
                    $this->waitForUpdateLock($request, 'select %from "inventory_items"%for update%');
                    DB::commit();
                    $this->response($request);
                    $this->assertSame(1, DB::table('staff_notifications')->where('source_kind', 'inventory_item')->where('source_id', $itemId)->count());
                    $this->assertSame(1, (int) DB::table('inventory_item_alert_states')->where('item_id', $itemId)->value('low_stock_revision'));
                    $this->assertSame(1, DB::table('audit_logs')->where('resource_type', 'staff_notifications')->where('action', 'created')->count());
                } finally {
                    $request->stop();
                }
            });
        } finally {
            if (DB::transactionLevel() > 0) DB::rollBack(0);
            config([$configKey => $originalSearchPath]);
            DB::purge($connection);
            DB::statement('DROP SCHEMA '.$schema.' CASCADE');
        }
    }

    public function test_concurrent_reads_bulk_cutoff_and_task_edits_preserve_inbox_consistency(): void
    {
        $connection = config('database.default');
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Snapshot semantics are verified on PostgreSQL.');
        }

        $schema = 'staff_inbox_'.bin2hex(random_bytes(8));
        $configKey = "database.connections.$connection.search_path";
        $originalSearchPath = config($configKey);
        DB::statement('CREATE SCHEMA '.$schema);
        config([$configKey => $schema]);
        DB::purge($connection);

        try {
            $this->assertSame(0, Artisan::call('migrate', ['--force' => true]), Artisan::output());
            $clinic = Tenant::where('slug', Tenant::DEFAULT_SLUG)->sole();
            app(TenantContext::class)->run($clinic, function () use ($schema, $clinic) {
                $owner = User::factory()->create();
                $role = Role::create(['name' => 'Inbox', 'slug' => 'inbox']);
                $owner->roles()->attach($role);
                foreach (['staff_notifications.view', 'staff_notifications.mark_read', 'appointments.view'] as $slug) {
                    $role->permissions()->attach(Permission::create(['slug' => $slug, 'name' => $slug]));
                }
                $token = $owner->createToken('inbox concurrency')->plainTextToken;
                $appointment = Appointment::factory()->create();
                $inbox = app(StaffNotificationInbox::class);
                $this->travel(-2)->minutes();
                $first = $inbox->recordAppointment($appointment->id, $owner->id, 'single-read');

                DB::beginTransaction();
                $originalRead = $inbox->markRead($owner, (string) $first->id)->read_at->toISOString();
                $this->travelBack();
                $read = $this->startRequest($schema, $clinic->id, $token, "/api/staff-notifications/{$first->id}/read");
                try {
                    $this->waitForUpdateLock($read);
                    DB::commit();
                    $this->assertSame($originalRead, $this->response($read)['read_at']);
                    $this->assertSame(1, DB::table('audit_logs')->where('resource_type', 'staff_notifications')->where('action', 'read')->count());
                } finally {
                    $read->stop();
                }

                // Reserve a lower sequence ID, then commit a higher, eligible row.
                $reservedId = DB::selectOne("SELECT nextval(pg_get_serial_sequence('staff_notifications', 'id')) AS id")->id;
                $eligible = $inbox->recordAppointment($appointment->id, $owner->id, 'bulk-eligible');
                $this->assertLessThan($eligible->id, $reservedId);
                DB::beginTransaction();
                DB::table('staff_notifications')->where('id', $eligible->id)->lockForUpdate()->first();
                $bulk = $this->startRequest($schema, $clinic->id, $token, '/api/staff-notifications/read-all');
                try {
                    $this->waitForUpdateLock($bulk);
                    $late = $inbox->recordAppointment($appointment->id, $owner->id, 'late-high-id');
                    DB::table('staff_notifications')->insert([
                        ...collect($late->getAttributes())->except('id')->all(),
                        'id' => $reservedId,
                        'event_key' => 'late-low-id',
                    ]);
                    DB::commit();

                    $this->assertSame(['marked_count' => 1, 'unread_count' => 2], $this->response($bulk));
                    $this->assertNotNull($eligible->refresh()->read_at);
                    $this->assertNull($late->refresh()->read_at);
                    $this->assertNull(DB::table('staff_notifications')->where('id', $reservedId)->value('read_at'));
                } finally {
                    $bulk->stop();
                }

                $this->verifyConcurrentTaskEdit($schema, $clinic, $owner, $role, $token);
            });
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack(0);
            }
            config([$configKey => $originalSearchPath]);
            DB::purge($connection);
            DB::statement('DROP SCHEMA '.$schema.' CASCADE');
        }
    }

    private function verifyConcurrentTaskEdit(string $schema, Tenant $clinic, User $actor, Role $actorRole, string $token): void
    {
        foreach (['tasks.update', 'tasks.view'] as $slug) {
            $actorRole->permissions()->attach(Permission::firstOrCreate(['slug' => $slug], ['name' => $slug]));
        }
        $assignee = User::factory()->create();
        $assignee->roles()->attach($actorRole);
        $workflow = app(TaskWorkflow::class);
        $task = $workflow->create([
            'assignee_id' => $assignee->id, 'description' => 'Concurrency fixture', 'due_date' => now()->addDays(2)->toDateString(),
        ], $actor);
        $change = ['due_date' => now()->addDays(3)->toDateString()];

        DB::beginTransaction();
        $workflow->update($task, $change, $actor);
        $request = $this->startRequest($schema, $clinic->id, $token, "/api/tasks/{$task->id}", 'PATCH', $change);
        try {
            $this->waitForUpdateLock($request, 'select %from "tasks"%for update%');
            DB::commit();
            $this->response($request);
            $this->assertSame(['task.assigned', 'task.due_date_changed'], StaffNotification::where('task_id', $task->id)->orderBy('id')->pluck('type')->all());
            $this->assertSame(2, $task->refresh()->staff_notification_revision);
        } finally {
            $request->stop();
        }
    }

    private function startRequest(string $schema, int $clinicId, string $token, string $path, string $method = 'POST', array $body = []): Process
    {
        $bootstrap = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
            $kernel->bootstrap();
            $connection = config('database.default');
            config(["database.connections.$connection.search_path" => getenv('INBOX_TEST_SCHEMA')]);
            Illuminate\Support\Facades\DB::purge($connection);
            Illuminate\Support\Facades\DB::select("SELECT set_config('application_name', ?, false)", ['staff-inbox-test-request']);
            $request = Illuminate\Http\Request::create(getenv('INBOX_TEST_PATH'), getenv('INBOX_TEST_METHOD'), server: [
                'HTTP_ACCEPT' => 'application/json',
                'HTTP_AUTHORIZATION' => 'Bearer '.getenv('INBOX_TEST_TOKEN'),
                'HTTP_X_TENANT_ID' => getenv('INBOX_TEST_CLINIC'),
                'CONTENT_TYPE' => 'application/json',
            ], content: getenv('INBOX_TEST_BODY'));
            $response = $kernel->handle($request);
            echo $response->getContent();
            exit($response->getStatusCode() === 200 ? 0 : 1);
            PHP;

        $process = new Process([PHP_BINARY, '-r', $bootstrap], base_path(), [
            'APP_ENV' => 'testing',
            'APP_KEY' => config('app.key'),
            'INBOX_TEST_SCHEMA' => $schema,
            'INBOX_TEST_PATH' => $path,
            'INBOX_TEST_METHOD' => $method,
            'INBOX_TEST_BODY' => json_encode($body, JSON_THROW_ON_ERROR),
            'INBOX_TEST_TOKEN' => $token,
            'INBOX_TEST_CLINIC' => (string) $clinicId,
        ], timeout: 75);
        $process->start();

        return $process;
    }

    private function waitForUpdateLock(Process $process, string $sqlPattern = 'update "staff_notifications"%'): void
    {
        $deadline = microtime(true) + 45;
        do {
            if (! $process->isRunning()) {
                $this->fail('Competing request exited before taking the update lock. '.$process->getOutput().$process->getErrorOutput());
            }
            DB::select('SELECT pg_stat_clear_snapshot()');
            $waiting = DB::selectOne(
                "SELECT pid FROM pg_stat_activity WHERE application_name = ? AND wait_event_type = 'Lock' AND query LIKE ?",
                ['staff-inbox-test-request', $sqlPattern]
            );
            if ($waiting !== null) {
                return;
            }
            usleep(25000);
        } while (microtime(true) < $deadline);

        $this->fail('Competing request never blocked on the notification row.');
    }

    private function response(Process $process): array
    {
        $this->assertSame(0, $process->wait(), $process->getOutput().$process->getErrorOutput());

        return json_decode($process->getOutput(), true, 512, JSON_THROW_ON_ERROR)['data'];
    }
}
