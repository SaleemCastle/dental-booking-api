<?php

namespace App\Services;

use App\Notifications\PatientPortalInvitation;
use App\Notifications\PatientPortalPasswordReset;
use Illuminate\Support\Facades\Notification;

final class PatientPortalDeliveryService
{
    public function enabled(): bool
    {
        return (bool) config('patient_portal.delivery_enabled');
    }

    public function invitationUrl(string $plainToken): ?string
    {
        $base = config('patient_portal.invitation_url');
        if (! $this->enabled() || ! is_string($base) || ! filter_var($base, FILTER_VALIDATE_URL)) {
            return null;
        }

        return $this->withToken($base, $plainToken);
    }

    public function passwordResetUrl(string $plainToken): ?string
    {
        $base = config('patient_portal.password_reset_url');
        if (! $this->enabled() || ! is_string($base) || ! filter_var($base, FILTER_VALIDATE_URL)) {
            return null;
        }

        return $this->withToken($base, $plainToken);
    }

    private function withToken(string $base, string $plainToken): ?string
    {
        if (app()->environment('production') && parse_url($base, PHP_URL_SCHEME) !== 'https') {
            return null;
        }

        return $base.(str_contains($base, '?') ? '&' : '?').'token='.rawurlencode($plainToken);
    }

    public function sendInvitation(string $email, string $url): void
    {
        Notification::route('mail', $email)->notify(new PatientPortalInvitation($url));
    }

    public function sendPasswordReset(string $email, string $url): void
    {
        Notification::route('mail', $email)->notify(new PatientPortalPasswordReset($url));
    }
}
