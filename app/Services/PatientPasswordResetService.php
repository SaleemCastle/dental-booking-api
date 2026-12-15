<?php

namespace App\Services;

use App\Models\PatientPrincipal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Throwable;

final class PatientPasswordResetService
{
    public function __construct(
        private readonly PatientIdentityLookup $lookup,
        private readonly PatientPortalDeliveryService $delivery,
        private readonly PatientAuthAuditService $audit,
    ) {}

    public function request(string $email): void
    {
        $emailHash = $this->lookup->hash($email);
        $principal = PatientPrincipal::where('email_lookup_hash', $emailHash)->where('status', 'active')->first();
        if ($principal === null) {
            $this->audit->record('password_reset.request', 'accepted', identifierHash: $emailHash);

            return;
        }

        $plainToken = bin2hex(random_bytes(32));
        $url = $this->delivery->passwordResetUrl($plainToken);
        if ($url === null) {
            $this->audit->record('password_reset.request', 'delivery_disabled', $principal->id, identifierHash: $emailHash);

            return;
        }

        DB::transaction(function () use ($emailHash, $plainToken): void {
            DB::table('patient_password_reset_tokens')->where('email_lookup_hash', $emailHash)
                ->whereNull('consumed_at')->whereNull('revoked_at')
                ->update(['revoked_at' => now('UTC')]);
            DB::table('patient_password_reset_tokens')->insert([
                'email_lookup_hash' => $emailHash,
                'token_hash' => hash('sha256', $plainToken),
                'expires_at' => now('UTC')->addMinutes(max(5, (int) config('patient_portal.password_reset_ttl_minutes', 30))),
                'attempts' => 0,
                'created_at' => now('UTC'),
            ]);
        }, 3);

        try {
            Notification::route('mail', $principal->email)->notify(new \App\Notifications\PatientPortalPasswordReset($url));
            $this->audit->record('password_reset.request', 'sent', $principal->id, identifierHash: $emailHash);
        } catch (Throwable) {
            DB::table('patient_password_reset_tokens')->where('token_hash', hash('sha256', $plainToken))
                ->update(['revoked_at' => now('UTC')]);
            $this->audit->record('password_reset.request', 'delivery_failed', $principal->id, identifierHash: $emailHash);
            Log::warning('Patient portal password-reset delivery failed.');
        }
    }

    public function reset(string $email, string $plainToken, string $password): bool
    {
        $emailHash = $this->lookup->hash($email);
        $tokenHash = hash('sha256', $plainToken);

        return DB::transaction(function () use ($emailHash, $tokenHash, $password): bool {
            $challenge = DB::table('patient_password_reset_tokens')->where('token_hash', $tokenHash)->lockForUpdate()->first();
            if ($challenge === null || $challenge->consumed_at !== null || $challenge->revoked_at !== null
                || $challenge->attempts >= 5 || now('UTC')->greaterThan($challenge->expires_at)) {
                $this->audit->record('password_reset.complete', 'denied', identifierHash: $emailHash);

                return false;
            }

            $principal = PatientPrincipal::where('email_lookup_hash', $emailHash)->lockForUpdate()->first();
            if ($principal === null || $principal->email_lookup_hash !== $challenge->email_lookup_hash || $principal->status !== 'active') {
                DB::table('patient_password_reset_tokens')->where('id', $challenge->id)
                    ->update(['attempts' => $challenge->attempts + 1, 'revoked_at' => $challenge->attempts + 1 >= 5 ? now('UTC') : null]);
                $this->audit->record('password_reset.complete', 'denied', $principal?->id, identifierHash: $emailHash);

                return false;
            }

            $principal->password = $password;
            $principal->save();
            DB::table('patient_password_reset_tokens')->where('id', $challenge->id)->update(['consumed_at' => now('UTC')]);
            DB::table('patient_api_tokens')->where('patient_principal_id', $principal->id)->whereNull('revoked_at')
                ->update(['revoked_at' => now('UTC'), 'updated_at' => now('UTC')]);
            $this->audit->record('password_reset.complete', 'success', $principal->id, identifierHash: $emailHash);

            return true;
        }, 3);
    }
}
