<?php

namespace App\Services;

use App\Models\PatientApiToken;
use App\Models\PatientPrincipal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;

final class PatientApiTokenService
{
    /** @return array{token: PatientApiToken, plain_text_token: string} */
    public function issue(PatientPrincipal $principal, string $name, ?string $familyId = null): array
    {
        $plain = bin2hex(random_bytes(32));
        $token = PatientApiToken::create([
            'public_id' => (string) Str::uuid(),
            'patient_principal_id' => $principal->id,
            'family_id' => $familyId ?? (string) Str::uuid(),
            'token_hash' => hash('sha256', $plain),
            'name' => $name,
            'abilities' => ['patient:mobile'],
            'expires_at' => now('UTC')->addMinutes(max(5, (int) config('patient_portal.access_token_ttl_minutes', 60))),
        ]);

        return ['token' => $token, 'plain_text_token' => $plain];
    }

    /** @return array{token: PatientApiToken, plain_text_token: string} */
    public function rotate(PatientApiToken $current, PatientPrincipal $principal): array
    {
        return DB::transaction(function () use ($current, $principal): array {
            $locked = PatientApiToken::whereKey($current->id)->lockForUpdate()->firstOrFail();
            if ($locked->patient_principal_id !== $principal->id || $locked->revoked_at !== null || $locked->expires_at->isPast()) {
                throw new UnauthorizedHttpException('Bearer', 'The patient session is no longer valid.');
            }

            $new = $this->issue($principal, $locked->name, $locked->family_id);
            $locked->forceFill(['revoked_at' => now('UTC'), 'replaced_by_id' => $new['token']->id])->save();

            return $new;
        }, 3);
    }

    public function revoke(PatientApiToken $token, PatientPrincipal $principal): void
    {
        if ($token->patient_principal_id === $principal->id && $token->revoked_at === null) {
            $token->forceFill(['revoked_at' => now('UTC')])->save();
        }
    }

    public function revokeFamily(string $familyId): void
    {
        PatientApiToken::where('family_id', $familyId)->whereNull('revoked_at')
            ->update(['revoked_at' => now('UTC'), 'updated_at' => now('UTC')]);
    }
}
