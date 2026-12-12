<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\ConversationMessage;
use App\Models\ConversationThread;
use App\Models\Patient;
use App\Models\Role;
use App\Models\StaffNotification;
use App\Models\Task;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

final class StaffNotificationInbox
{
    private const OPERATIONAL_SOURCES = [
        StaffNotification::INVENTORY_LOW_STOCK => ['inventory_item', 'inventory_items', 'inventory_reports.view', false],
        StaffNotification::INVENTORY_LOT_EXPIRING => ['inventory_lot', 'inventory_lots', 'inventory_reports.view', false],
        StaffNotification::SUPPLIER_CREATED => ['supplier', 'procurement_suppliers', 'suppliers.view', false],
        StaffNotification::SUPPLIER_STATUS_CHANGED => ['supplier', 'procurement_suppliers', 'suppliers.view', false],
        StaffNotification::PURCHASE_ORDER_CREATED => ['purchase_order', 'procurement_orders', 'purchase_orders.view', false],
        StaffNotification::PURCHASE_ORDER_REPLACED => ['purchase_order', 'procurement_orders', 'purchase_orders.view', false],
        StaffNotification::SUPPLIER_RECEIPT_RECORDED => ['supplier_receipt', 'procurement_supplier_receipts', 'supplier_receipts.view', false],
        StaffNotification::SUPPLIER_INVOICE_RECORDED => ['supplier_invoice', 'procurement_supplier_invoices', 'supplier_invoices.view', false],
        StaffNotification::PRIOR_AUTHORIZATION_STATUS_CHANGED => ['insurance_prior_authorization', 'insurance_prior_authorizations', 'insurance_prior_authorizations.view', true],
        StaffNotification::INSURANCE_CLAIM_STATUS_CHANGED => ['insurance_claim', 'insurance_claims', 'insurance_claims.view', true],
    ];

    public function __construct(private readonly AuditLogService $audit) {}

    /** Trusted entry point for a known appointment occurrence. */
    public function recordAppointment(int $appointmentId, int $recipientId, string $eventKey): ?StaffNotification
    {
        app(TenantContext::class)->requireId();
        if (! preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,99}\z/', $eventKey)) {
            throw new InvalidArgumentException('An appointment occurrence requires a stable event key.');
        }

        $appointment = Appointment::query()->findOrFail($appointmentId);

        return $this->record([
            'recipient_user_id' => $recipientId,
            'appointment_id' => $appointment->id,
            'type' => StaffNotification::APPOINTMENT_ACTIVITY,
            'event_key' => $eventKey,
        ], ['patient_id' => $appointment->patient_id]);
    }

    /** Called inside the original send transaction using its persisted recipient snapshot. */
    public function recordInternalMessage(ConversationThread $thread, ConversationMessage $message): void
    {
        if ($thread->patient_id !== null || $message->kind !== 'message') {
            return;
        }

        $recipients = $thread->participants()->active()->whereIn('id', $message->recipient_ids)
            ->whereNotNull('user_id')->where('user_id', '<>', $message->actor_id)->select('user_id');
        foreach (User::forCurrentTenant()->whereIn('id', $recipients)->get() as $recipient) {
            if ($recipient->hasPermission('staff_notifications.view') && $this->canReceiveInternalMessages($recipient)) {
                $this->record([
                    'recipient_user_id' => $recipient->id,
                    'type' => StaffNotification::MESSAGE_RECEIVED,
                    'conversation_message_id' => $message->id,
                ], [
                    'conversation_thread_id' => $thread->id,
                    'event_key' => 'message:'.$message->id,
                ], $message->actor_id);
            }
        }
    }

    /** Called while the task workflow holds its source lock. */
    public function recordTaskChange(Task $task, User $assignee, User $actor, string $type): void
    {
        if ($actor->id === $assignee->id || ! in_array($task->status, Task::OPEN_STATUSES, true)) {
            return;
        }

        $permissions = $assignee->permissionSlugs();
        if ($assignee->hasRole('patient') || ! in_array('staff_notifications.view', $permissions, true)
            || ! $this->canViewSource($assignee, $permissions, 'tasks.view', Task::class)
            || ($task->patient_id !== null && ! $this->canViewSource($assignee, $permissions, 'patients.view', \App\Models\Patient::class))) {
            return;
        }

        $this->record([
            'recipient_user_id' => $assignee->id,
            'task_id' => $task->id,
            'type' => $type,
            'event_key' => 'task:'.$task->staff_notification_revision,
        ], ['patient_id' => $task->patient_id, 'task_assignment_revision' => $task->staff_assignment_revision], $actor->id);
    }

    /** Record a source-linked operational event for clinic members with live source access. */
    public function recordOperational(string $type, int $sourceId, string $eventKey, ?int $patientId = null, ?int $actorId = null): void
    {
        app(TenantContext::class)->requireId();
        $definition = self::OPERATIONAL_SOURCES[$type] ?? null;
        if ($definition === null || ! preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,99}\z/', $eventKey)) {
            throw new InvalidArgumentException('An operational notification requires a supported type and stable event key.');
        }
        [$kind, $table, , $patientScoped] = $definition;
        $source = DB::table($table)->where('tenant_id', app(TenantContext::class)->requireId())->where('id', $sourceId)->first();
        if (! $source || ($patientScoped && ((int) $source->patient_id !== $patientId || $patientId === null))
            || (! $patientScoped && $patientId !== null)) {
            throw new InvalidArgumentException('Operational notification source is outside the active clinic or patient scope.');
        }
        $tenant = \App\Models\Tenant::where('active', true)->findOrFail(app(TenantContext::class)->requireId());

        foreach (User::forCurrentTenant()->orderBy('id')->get() as $recipient) {
            if ($recipient->hasRole('patient') || ! $this->canViewOperational($recipient, $type, $patientId)) {
                continue;
            }
            $this->record([
                'recipient_user_id' => $recipient->id,
                'source_kind' => $kind,
                'source_id' => $sourceId,
                'type' => $type,
                'event_key' => $eventKey,
            ], ['patient_id' => $patientId], $actorId);
        }
    }

    public function visible(User $user, bool $markRead = false): Builder
    {
        app(TenantContext::class)->requireId();
        $permissions = $user->permissionSlugs();
        abort_unless(! $user->hasRole('patient')
            && in_array('staff_notifications.view', $permissions, true)
            && (! $markRead || in_array('staff_notifications.mark_read', $permissions, true)), 403);

        $types = [];
        if ($this->canViewSource($user, $permissions, 'appointments.view', Appointment::class)) {
            $types[] = StaffNotification::APPOINTMENT_ACTIVITY;
        }
        if ($this->canReceiveInternalMessages($user)) {
            $types[] = StaffNotification::MESSAGE_RECEIVED;
        }
        if ($this->canViewSource($user, $permissions, 'tasks.view', Task::class)) {
            array_push($types, ...StaffNotification::TASK_TYPES);
        }
        foreach (self::OPERATIONAL_SOURCES as $type => [, , $permission]) {
            if ($this->canViewOperationalPermission($user, $permissions, $permission, str_starts_with($type, 'insurance.'))) {
                $types[] = $type;
            }
        }
        $canViewPatients = $this->canViewSource($user, $permissions, 'patients.view', \App\Models\Patient::class);

        return StaffNotification::query()
            ->where('recipient_user_id', $user->id)
            ->whereIn('type', $types)
            ->where(function (Builder $sources) use ($user, $canViewPatients) {
                $sources->whereHas('appointment', fn (Builder $query) => $query
                    ->whereColumn('appointment.patient_id', 'staff_notifications.patient_id'))
                    ->orWhereHas('conversationThread', fn (Builder $query) => $query->whereNull('patient_id')
                        ->whereHas('participants', fn (Builder $participants) => $participants->active()->where('user_id', $user->id)))
                    ->orWhereHas('task', fn (Builder $query) => $query->where('assignee_id', $user->id)
                        ->whereColumn('tasks.staff_assignment_revision', 'staff_notifications.task_assignment_revision')
                        ->whereRaw('tasks.patient_id IS NOT DISTINCT FROM staff_notifications.patient_id')
                        ->when(! $canViewPatients, fn (Builder $tasks) => $tasks->whereNull('tasks.patient_id')));
                foreach ($this->operationalTypesFor($user, $user->permissionSlugs()) as $type) {
                    [$kind, $table, , $patientScoped] = self::OPERATIONAL_SOURCES[$type];
                    $authorizedSourceIds = $patientScoped ? $this->authorizedPatientSourceIds($user, $type, $kind, $table) : null;
                    $sources->orWhere(function (Builder $operational) use ($type, $kind, $table, $patientScoped, $authorizedSourceIds) {
                        $operational->where('type', $type)->where('source_kind', $kind)->whereExists(function ($source) use ($table, $patientScoped) {
                            $source->selectRaw('1')->from($table)
                                ->whereColumn($table.'.id', 'staff_notifications.source_id')
                                ->whereColumn($table.'.tenant_id', 'staff_notifications.tenant_id')
                                ->when($patientScoped, fn ($q) => $q->whereColumn($table.'.patient_id', 'staff_notifications.patient_id'));
                        });
                        if ($patientScoped) $operational->whereIn('source_id', $authorizedSourceIds);
                    });
                }
            });
    }

    public function markRead(User $user, string $id): StaffNotification
    {
        return DB::transaction(function () use ($user, $id) {
            $query = $this->visible($user, markRead: true);
            abort_if(filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false, 404);
            $query->whereKey($id);
            $changed = (clone $query)->whereNull('read_at')->update(['read_at' => now('UTC')]);
            $notification = $query->firstOrFail();
            if ($changed) {
                $this->audit->record('read', 'staff_notifications', $notification->id, $user->id);
            }

            return $notification;
        }, 3);
    }

    public function markAllRead(User $user): array
    {
        return DB::transaction(function () use ($user) {
            // One UPDATE establishes the PostgreSQL snapshot for eligibility and cutoff.
            // An insert that commits later stays unread even if it has a lower sequence ID.
            $marked = $this->visible($user, markRead: true)->whereNull('read_at')->update(['read_at' => now('UTC')]);
            if ($marked) {
                $this->audit->record('read_all', 'staff_notifications', $user->id, $user->id);
            }

            return ['marked_count' => $marked, 'unread_count' => $this->visible($user)->whereNull('read_at')->count()];
        }, 3);
    }

    private function canReceiveInternalMessages(User $user): bool
    {
        return ! $user->hasRole(Role::ADMIN) && app(MessagingService::class)->permitted($user, 'internal_view');
    }

    /** These policies apply the same clinic-wide view rule to viewAny and view. */
    private function canViewSource(User $user, array $permissions, string $grant, string $model): bool
    {
        return in_array($grant, $permissions, true) && Gate::forUser($user)->allows('viewAny', $model);
    }

    private function canViewOperational(User $user, string $type, ?int $patientId): bool
    {
        [, , $permission, $patientScoped] = self::OPERATIONAL_SOURCES[$type];

        return $this->canViewOperationalPermission($user, $user->permissionSlugs(), $permission, $patientScoped)
            && (! $patientScoped || ($patientId !== null && ($patient = Patient::find($patientId)) !== null
                && Gate::forUser($user)->allows('view', $patient)));
    }

    private function canViewOperationalPermission(User $user, array $permissions, string $permission, bool $patientScoped): bool
    {
        return in_array('staff_notifications.view', $permissions, true)
            && in_array($permission, $permissions, true)
            && (! $patientScoped || (in_array('patients.view', $permissions, true)
                && Gate::forUser($user)->allows('viewAny', Patient::class)));
    }

    private function operationalTypesFor(User $user, array $permissions): array
    {
        return array_keys(array_filter(self::OPERATIONAL_SOURCES, fn ($source) =>
            $this->canViewOperationalPermission($user, $permissions, $source[2], $source[3])));
    }

    private function authorizedPatientSourceIds(User $user, string $type, string $kind, string $table): array
    {
        $ids = DB::table('staff_notifications')->where('tenant_id', app(TenantContext::class)->requireId())
            ->where('recipient_user_id', $user->id)->where('type', $type)->where('source_kind', $kind)->pluck('source_id');
        if ($ids->isEmpty()) return [];
        return DB::table($table)->where('tenant_id', app(TenantContext::class)->requireId())->whereIn('id', $ids)->get(['id', 'patient_id'])
            ->filter(function ($source) use ($user) {
                $patient = Patient::where('tenant_id', app(TenantContext::class)->requireId())->find($source->patient_id);
                return $patient !== null && Gate::forUser($user)->allows('view', $patient);
            })->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    private function record(array $key, array $attributes, ?int $actorId = null): ?StaffNotification
    {
        return DB::transaction(function () use ($key, $attributes, $actorId) {
            if (! app(StaffNotificationPreferenceService::class)->enabled((int) $key['recipient_user_id'], $key['type'])) {
                return null;
            }

            $notification = StaffNotification::firstOrCreate($key, $attributes);
            if ($notification->wasRecentlyCreated) {
                $this->audit->record('created', 'staff_notifications', $notification->id, $actorId);
            }

            return $notification;
        }, 3);
    }
}
