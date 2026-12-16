<?php

namespace App\Services;

use App\Documents\DocumentProtection;
use App\Models\Patient;
use App\Models\PatientDocument;
use App\Models\PatientDocumentAccessGrant;
use App\Models\PatientPrincipalLink;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class PatientDocumentAccessWorkflow
{
    public function __construct(private readonly AuditLogService $audit, private readonly DocumentProtection $protection) {}

    public function grant(Patient $patient, PatientDocument $document, array $input, User $actor): PatientDocumentAccessGrant
    {
        Gate::forUser($actor)->authorize('share', $document);
        if (array_diff(array_keys($input), ['patient_ref', 'expires_at']) !== []) {
            throw ValidationException::withMessages(['request' => ['Unsupported document access fields were supplied.']]);
        }
        $data = Validator::make($input, [
            'patient_ref' => ['required', 'uuid'],
            'expires_at' => ['required', 'date', 'after:now'],
        ])->validate();

        return DB::transaction(function () use ($patient, $document, $actor, $data): PatientDocumentAccessGrant {
            $patient = Patient::query()->lockForUpdate()->findOrFail($patient->id);
            $document = PatientDocument::query()->where('patient_id', $patient->id)->lockForUpdate()->findOrFail($document->id);
            Gate::forUser($actor)->authorize('share', $document);
            abort_unless($document->clinical_note_id === null, 422, 'Documents linked to private clinical notes cannot be shared with the patient.');
            $version = $this->protection->version($document);
            $series = $version->series;
            $this->protection->assertReadable($document);
            $hasEvidenceLinks = DB::table('document_evidence_links')->join('document_versions', 'document_versions.id', '=', 'document_evidence_links.version_id')
                ->where('document_versions.series_id', $series->id)->exists();
            abort_unless($series->owner_scope === 'patient' && $series->classification === 'clinical' && $version->scan_status === 'clean' && ! $hasEvidenceLinks, 422,
                'Only clean, patient-owned clinical documents can be shared.');
            $link = PatientPrincipalLink::query()->where('public_id', $data['patient_ref'])->where('patient_id', $patient->id)
                ->where('status', 'active')->where(fn ($query) => $query->whereNull('authority_expires_at')->orWhere('authority_expires_at', '>', now('UTC')))
                ->where(fn ($query) => $query->where('relationship_type', 'self')->orWhere(fn ($guardian) => $guardian
                    ->where('relationship_type', 'guardian')->whereNotNull('authority_verified_at')->whereIn('authority_type', ['parent', 'legal_guardian', 'court_order'])))
                ->lockForUpdate()->firstOrFail();
            $grantedAt = now('UTC');
            $expiresAt = Carbon::parse($data['expires_at'], 'UTC');
            if ($expiresAt->lessThanOrEqualTo($grantedAt) || $expiresAt->greaterThan($grantedAt->copy()->addDays(30))) {
                throw ValidationException::withMessages(['expires_at' => ['Access expiry must be within 30 days.']]);
            }
            $existing = PatientDocumentAccessGrant::query()->where('patient_document_id', $document->id)
                ->where('patient_principal_link_id', $link->id)->whereNull('revoked_at')->where('expires_at', '>', now('UTC'))->first();
            if ($existing !== null) {
                return $existing;
            }
            $grant = new PatientDocumentAccessGrant;
            $grant->forceFill([
                'public_id' => (string) Str::uuid(), 'patient_id' => $patient->id,
                'patient_principal_link_id' => $link->id, 'patient_document_id' => $document->id,
                'granted_by_user_id' => $actor->id, 'granted_at' => $grantedAt,
                'expires_at' => $expiresAt,
            ])->save();
            $this->audit->record('granted', 'patient_document_access_grants', $grant->id, $actor->id);

            return $grant;
        }, 3);
    }

    public function revoke(Patient $patient, PatientDocument $document, PatientDocumentAccessGrant $grant, User $actor): void
    {
        Gate::forUser($actor)->authorize('share', $document);
        DB::transaction(function () use ($patient, $document, $grant, $actor): void {
            $patient = Patient::query()->findOrFail($patient->id);
            $document = PatientDocument::query()->where('patient_id', $patient->id)->findOrFail($document->id);
            $grant = PatientDocumentAccessGrant::query()->where('patient_document_id', $document->id)->whereKey($grant->id)->lockForUpdate()->firstOrFail();
            Gate::forUser($actor)->authorize('share', $document);
            if ($grant->revoked_at !== null) {
                return;
            }
            $grant->forceFill(['revoked_at' => now('UTC'), 'revoked_by_user_id' => $actor->id])->save();
            $this->audit->record('revoked', 'patient_document_access_grants', $grant->id, $actor->id);
        }, 3);
    }
}
