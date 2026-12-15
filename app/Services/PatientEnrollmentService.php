<?php

namespace App\Services;

use App\Models\Patient;
use App\Models\PatientApiToken;
use App\Models\PatientEnrollmentChallenge;
use App\Models\PatientPrincipal;
use App\Models\PatientPrincipalLink;
use App\Models\Tenant;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

final class PatientEnrollmentService
{
    public function __construct(
        private readonly PatientIdentityLookup $lookup,
        private readonly PatientPortalDeliveryService $delivery,
        private readonly PatientApiTokenService $tokens,
        private readonly PatientAuthAuditService $audit,
    ) {}

    public function invite(Patient $patient, array $input, User $actor): PatientEnrollmentChallenge
    {
        $tenantId = app(\App\Tenancy\TenantContext::class)->requireId();
        if (! $actor->isMemberOfCurrentTenant() || ! $actor->hasPermission('patient_portal.invitations.manage')) {
            throw new AuthorizationException;
        }
        $patient = Patient::query()->active()->findOrFail($patient->id);

        $data = Validator::make($input, [
            'email' => ['required', 'email:rfc', 'max:254'],
            'relationship_type' => ['required', Rule::in(['self', 'guardian'])],
            'verification_method' => ['required', Rule::in(['in_person', 'verified_callback'])],
            'authority_type' => ['exclude_unless:relationship_type,guardian', 'required', Rule::in(['parent', 'legal_guardian', 'court_order', 'other'])],
            'authority_reference' => ['exclude_unless:relationship_type,guardian', 'required', 'string', 'min:3', 'max:255'],
            'authority_verification_method' => ['exclude_unless:relationship_type,guardian', 'required', Rule::in(['in_person', 'document_review', 'verified_callback'])],
            'authority_expires_at' => ['sometimes', 'nullable', 'date', 'after:today'],
            'tenant_id' => ['prohibited'], 'clinic_id' => ['prohibited'], 'patient_id' => ['prohibited'],
            'guardian_id' => ['prohibited'], 'verified_by_user_id' => ['prohibited'], 'verified_at' => ['prohibited'],
            'authority_verified_by_user_id' => ['prohibited'], 'authority_verified_at' => ['prohibited'],
            'contact_verified_at' => ['prohibited'], 'status' => ['prohibited'], 'token' => ['prohibited'],
        ])->validate();

        if (! $this->delivery->enabled() || $this->delivery->invitationUrl('placeholder') === null) {
            abort(503, 'Patient portal invitation delivery is not configured.');
        }

        $email = $this->lookup->normalize($data['email']);
        $emailHash = $this->lookup->hash($email);
        $plainToken = bin2hex(random_bytes(32));
        $challenge = DB::transaction(function () use ($patient, $actor, $tenantId, $data, $email, $emailHash, $plainToken): PatientEnrollmentChallenge {
            $challenge = PatientEnrollmentChallenge::create([
                'token_hash' => hash('sha256', $plainToken),
                'tenant_id' => $tenantId,
                'patient_id' => $patient->id,
                'invited_by_user_id' => $actor->id,
                'relationship_type' => $data['relationship_type'],
                'email_lookup_hash' => $emailHash,
                'email_encrypted' => Crypt::encryptString($email),
                'verification_method' => $data['verification_method'],
                'authority_type' => $data['authority_type'] ?? null,
                'authority_reference' => $data['authority_reference'] ?? null,
                'authority_verification_method' => $data['authority_verification_method'] ?? null,
                'authority_verified_by_user_id' => $data['relationship_type'] === 'guardian' ? $actor->id : null,
                'authority_verified_at' => $data['relationship_type'] === 'guardian' ? now('UTC') : null,
                'authority_expires_at' => $data['authority_expires_at'] ?? null,
                'contact_verified_at' => null,
                'expires_at' => now('UTC')->addMinutes(max(5, (int) config('patient_portal.invitation_ttl_minutes', 60))),
            ]);
            $this->audit->record('enrollment.invitation_created', 'success', tenantId: $tenantId, identifierHash: $emailHash);

            return $challenge;
        }, 3);

        $url = $this->delivery->invitationUrl($plainToken);
        try {
            Notification::route('mail', $email)->notify(new \App\Notifications\PatientPortalInvitation($url));
        } catch (Throwable) {
            $challenge->forceFill(['revoked_at' => now('UTC')])->save();
            $this->audit->record('enrollment.invitation_delivery_failed', 'failed', tenantId: $tenantId, identifierHash: $emailHash);
            Log::warning('Patient portal invitation delivery failed.');
            abort(503, 'Patient portal invitation delivery failed.');
        }

        return $challenge;
    }

    /** @return array{ok: bool, principal?: PatientPrincipal, link?: PatientPrincipalLink, session?: array} */
    public function claim(string $plainToken, string $password, string $deviceName, ?\Illuminate\Http\Request $request = null): array
    {
        $tokenHash = hash('sha256', $plainToken);

        return DB::transaction(function () use ($tokenHash, $password, $deviceName, $request): array {
            $challenge = PatientEnrollmentChallenge::where('token_hash', $tokenHash)->lockForUpdate()->first();
            if ($challenge === null || $challenge->consumed_at !== null || $challenge->revoked_at !== null
                || $challenge->expires_at->isPast() || $challenge->attempts >= 5) {
                $this->audit->record('enrollment.claim', 'denied', request: $request);

                return ['ok' => false];
            }

            $tenant = Tenant::whereKey($challenge->tenant_id)->where('active', true)->first();
            $patient = Patient::withoutGlobalScope('tenant')->where('tenant_id', $challenge->tenant_id)
                ->active()->whereKey($challenge->patient_id)->first();
            if ($tenant === null || $patient === null) {
                $challenge->forceFill(['revoked_at' => now('UTC')])->save();
                $this->audit->record('enrollment.claim', 'denied', tenantId: $challenge->tenant_id, identifierHash: $challenge->email_lookup_hash, request: $request);

                return ['ok' => false];
            }

            $principal = PatientPrincipal::where('email_lookup_hash', $challenge->email_lookup_hash)->lockForUpdate()->first();
            if ($principal !== null && ($principal->status !== 'active' || ! Hash::check($password, $principal->password))) {
                $challenge->forceFill([
                    'attempts' => $challenge->attempts + 1,
                    'revoked_at' => $challenge->attempts + 1 >= 5 ? now('UTC') : null,
                ])->save();
                $this->audit->record('enrollment.claim', 'denied', tenantId: $challenge->tenant_id, identifierHash: $challenge->email_lookup_hash, request: $request);

                return ['ok' => false];
            }

            if ($principal === null) {
                $principal = new PatientPrincipal;
                $principal->email = Crypt::decryptString($challenge->email_encrypted);
                $principal->password = $password;
                $principal->status = 'active';
                $principal->email_verified_at = now('UTC');
                $principal->save();
            }

            $link = PatientPrincipalLink::withoutGlobalScope('tenant')
                ->where('tenant_id', $challenge->tenant_id)
                ->where('patient_id', $challenge->patient_id)
                ->where('patient_principal_id', $principal->id)
                ->where('relationship_type', $challenge->relationship_type)
                ->where('status', 'active')->first();

            if ($link === null) {
                $link = app(\App\Tenancy\TenantContext::class)->run($tenant, fn () => PatientPrincipalLink::create([
                    'public_id' => (string) Str::uuid(),
                    'tenant_id' => $challenge->tenant_id,
                    'patient_id' => $challenge->patient_id,
                    'patient_principal_id' => $principal->id,
                    'relationship_type' => $challenge->relationship_type,
                    'status' => 'active',
                    'verification_method' => 'invitation_email',
                    'verified_by_user_id' => $challenge->invited_by_user_id,
                    'verified_at' => now('UTC'),
                    'authority_type' => $challenge->authority_type,
                    'authority_reference' => $challenge->authority_reference,
                    'authority_verification_method' => $challenge->authority_verification_method,
                    'authority_verified_by_user_id' => $challenge->authority_verified_by_user_id,
                    'authority_verified_at' => $challenge->authority_verified_at,
                    'authority_expires_at' => $challenge->authority_expires_at,
                ]));
            }

            $challenge->forceFill(['contact_verified_at' => now('UTC'), 'consumed_at' => now('UTC')])->save();
            $principal->forceFill(['last_login_at' => now('UTC')])->save();
            $session = $this->tokens->issue($principal, $deviceName);
            $this->audit->record('enrollment.claim', 'success', $principal->id, $challenge->tenant_id, $challenge->email_lookup_hash, $request, ['link_id' => $link->public_id]);

            return ['ok' => true, 'principal' => $principal, 'link' => $link, 'session' => $session];
        }, 3);
    }

    public function revoke(Patient $patient, string $linkPublicId, User $actor): PatientPrincipalLink
    {
        $tenantId = app(\App\Tenancy\TenantContext::class)->requireId();
        if (! $actor->isMemberOfCurrentTenant() || ! $actor->hasPermission('patient_portal.invitations.manage')) {
            throw new AuthorizationException;
        }

        return DB::transaction(function () use ($patient, $linkPublicId, $actor, $tenantId): PatientPrincipalLink {
            $link = PatientPrincipalLink::where('tenant_id', $tenantId)
                ->where('patient_id', $patient->id)->where('public_id', $linkPublicId)
                ->lockForUpdate()->firstOrFail();
            if ($link->status !== 'revoked') {
                $link->forceFill([
                    'status' => 'revoked',
                    'revoked_by_user_id' => $actor->id,
                    'revoked_at' => now('UTC'),
                    'revocation_reason' => 'clinic_revoked',
                ])->save();
                app(AuditLogService::class)->record('revoked', 'patient_principal_links', $link->id, $actor->id);
                $this->audit->record('relationship.revoked', 'success', $link->patient_principal_id, $tenantId, metadata: ['link_id' => $link->public_id]);
            }

            return $link;
        }, 3);
    }
}
