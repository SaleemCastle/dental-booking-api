<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\StaffNotification;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use InvalidArgumentException;

final class StaffNotificationInbox
{
    public function __construct(private readonly AuditLogService $audit) {}

    /** Trusted entry point for a known appointment occurrence. */
    public function recordAppointment(int $appointmentId, int $recipientId, string $eventKey): StaffNotification
    {
        app(TenantContext::class)->requireId();
        if (! preg_match('/\A[A-Za-z0-9][A-Za-z0-9._:-]{0,99}\z/', $eventKey)) {
            throw new InvalidArgumentException('An appointment occurrence requires a stable event key.');
        }

        return DB::transaction(function () use ($appointmentId, $recipientId, $eventKey) {
            $appointment = Appointment::query()->findOrFail($appointmentId);
            $notification = StaffNotification::firstOrCreate([
                'recipient_user_id' => $recipientId,
                'appointment_id' => $appointment->id,
                'type' => StaffNotification::APPOINTMENT_ACTIVITY,
                'event_key' => $eventKey,
            ], ['patient_id' => $appointment->patient_id]);

            if ($notification->wasRecentlyCreated) {
                $this->audit->record('created', 'staff_notifications', $notification->id, null);
            }

            return $notification;
        }, 3);
    }

    public function visible(User $user, bool $markRead = false): Builder
    {
        app(TenantContext::class)->requireId();
        $permissions = $user->permissionSlugs();
        abort_unless(! $user->hasRole('patient')
            && in_array('staff_notifications.view', $permissions, true)
            && (! $markRead || in_array('staff_notifications.mark_read', $permissions, true)), 403);

        // AppointmentPolicy currently applies the same clinic-wide rule to viewAny and view.
        $canViewAppointments = in_array('appointments.view', $permissions, true)
            && Gate::forUser($user)->allows('viewAny', Appointment::class);

        return StaffNotification::query()
            ->where('recipient_user_id', $user->id)
            ->where('type', StaffNotification::APPOINTMENT_ACTIVITY)
            ->whereHas('appointment', fn (Builder $query) => $query
                ->whereColumn('appointment.patient_id', 'staff_notifications.patient_id'))
            ->when(! $canViewAppointments, fn (Builder $query) => $query->whereRaw('1 = 0'));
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
}
