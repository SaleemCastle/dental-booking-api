<?php

namespace App\Auth;

use App\Models\PatientApiToken;
use App\Models\PatientPrincipal;
use App\Services\PatientAuthAuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PatientTokenAuthenticator
{
    public function authenticate(Request $request): ?PatientPrincipal
    {
        $plainToken = $request->bearerToken();
        if (! is_string($plainToken) || strlen($plainToken) < 40 || strlen($plainToken) > 200) {
            return null;
        }

        $token = PatientApiToken::with('principal')->where('token_hash', hash('sha256', $plainToken))->first();
        if ($token === null) {
            return null;
        }

        if ($token->revoked_at !== null) {
            if ($token->replaced_by_id !== null) {
                $this->revokeFamilyAfterReplay($token, $request);
            }

            return null;
        }

        if ($token->expires_at->isPast() || $token->principal->status !== 'active' || ! $this->hasActiveClinicLink($token->principal->id)) {
            $token->forceFill(['revoked_at' => now('UTC')])->save();
            return null;
        }

        $token->forceFill(['last_used_at' => now('UTC')])->save();
        $request->attributes->set('patient_api_token', $token);

        return $token->principal;
    }

    private function hasActiveClinicLink(int $principalId): bool
    {
        return DB::table('patient_principal_links')
            ->join('tenants', 'tenants.id', '=', 'patient_principal_links.tenant_id')
            ->join('patient', function ($join): void {
                $join->on('patient.id', '=', 'patient_principal_links.patient_id')
                    ->on('patient.tenant_id', '=', 'patient_principal_links.tenant_id');
            })
            ->where('patient_principal_links.patient_principal_id', $principalId)
            ->where('patient_principal_links.status', 'active')
            ->where('tenants.active', true)
            ->whereNull('patient.archived_at')
            ->where(function ($query): void {
                $query->whereNull('patient_principal_links.authority_expires_at')
                    ->orWhere('patient_principal_links.authority_expires_at', '>', now('UTC'));
            })->exists();
    }

    private function revokeFamilyAfterReplay(PatientApiToken $token, Request $request): void
    {
        DB::transaction(function () use ($token, $request): void {
            PatientApiToken::where('family_id', $token->family_id)
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now('UTC'), 'updated_at' => now('UTC')]);
            app(PatientAuthAuditService::class)->record(
                'token.replay_detected', 'denied', $token->patient_principal_id, request: $request,
            );
        }, 3);
    }
}
