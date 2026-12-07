<?php

namespace App\Services;

use App\Models\StaffNotification;
use App\Models\StaffNotificationPreference;
use App\Models\User;
use App\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;

final class StaffNotificationPreferenceService
{
    public function authorize(User $user): void
    {
        abort_unless(! $user->hasRole('patient') && $user->isMemberOfCurrentTenant()
            && $user->hasPermission('staff_notifications.view'), 403);
    }

    public function all(User $user): array
    {
        $this->authorize($user);
        $stored = StaffNotificationPreference::where('recipient_user_id', $user->id)->where('channel', 'in_app')
            ->pluck('enabled', 'type');

        return array_map(fn (string $type) => [
            'event' => $type, 'channel' => 'in_app', 'enabled' => (bool) ($stored[$type] ?? true),
        ], StaffNotification::ALL_TYPES);
    }

    public function set(User $user, string $type, bool $enabled): array
    {
        $this->authorize($user);
        abort_unless(in_array($type, StaffNotification::ALL_TYPES, true), 422);

        return DB::transaction(function () use ($user, $type, $enabled) {
            $tenantId = app(TenantContext::class)->requireId();
            DB::table('tenant_user')->where('tenant_id', $tenantId)->where('user_id', $user->id)->lockForUpdate()->first();
            $existing = StaffNotificationPreference::where('recipient_user_id', $user->id)
                ->where('type', $type)->where('channel', 'in_app')->lockForUpdate()->first();
            if (! $existing && $enabled) {
                return ['event' => $type, 'channel' => 'in_app', 'enabled' => true];
            }

            $now = now('UTC');
            $created = DB::table('staff_notification_preferences')->insertOrIgnore([
                'tenant_id' => $tenantId, 'recipient_user_id' => $user->id, 'type' => $type,
                'channel' => 'in_app', 'enabled' => $enabled, 'created_at' => $now, 'updated_at' => $now,
            ]) > 0;
            $preference = StaffNotificationPreference::where('recipient_user_id', $user->id)
                ->where('type', $type)->where('channel', 'in_app')->lockForUpdate()->firstOrFail();
            $changed = $created ? ! $enabled : (bool) $preference->enabled !== $enabled;
            if (! $created && $changed) {
                $preference->update(['enabled' => $enabled]);
            }
            if ($changed) {
                app(AuditLogService::class)->record($enabled ? 'enabled' : 'disabled',
                    'staff_notification_preferences', $preference->id, $user->id);
            }

            return ['event' => $type, 'channel' => 'in_app', 'enabled' => (bool) $preference->enabled];
        }, 3);
    }

    /** Missing rows are enabled by default to preserve existing inbox behavior. */
    public function enabled(int $recipientId, string $type): bool
    {
        $tenantId = app(TenantContext::class)->requireId();
        $member = DB::table('tenant_user')->where('tenant_id', $tenantId)->where('user_id', $recipientId)->lockForUpdate()->exists();
        if (! $member) {
            return false;
        }

        return (bool) (StaffNotificationPreference::where('recipient_user_id', $recipientId)
            ->where('type', $type)->where('channel', 'in_app')->lockForUpdate()->value('enabled') ?? true);
    }
}
