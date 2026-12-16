<?php

namespace App\Services;

use App\Documents\DocumentProtection;
use App\Documents\DocumentStorage;
use App\Models\PatientDocument;
use App\Models\PatientDocumentAccessGrant;
use App\Models\PatientIntakeSubmission;
use App\Models\PatientPrincipal;
use App\Models\PatientPrincipalLink;
use App\Models\PatientTreatmentPlanPublication;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class PatientMobileContentService
{
    public const FORM_VERSION = 'patient-intake-v1';
    public const CONSENT_VERSION = 'patient-intake-consent-v1';
    private const CONSENT_TEXT = 'I confirm these intake responses are accurate to the best of my knowledge and consent to sharing them with this clinic for care planning.';

    public function __construct(
        private readonly PatientSelfService $patients,
        private readonly PatientAuthAuditService $audit,
        private readonly DocumentProtection $protection,
        private readonly DocumentStorage $storage,
    ) {}

    public function treatmentPlans(PatientPrincipal $principal, int $tenantId, string $patientRef): array
    {
        [$link, $patient] = $this->patients->resolve($principal, $tenantId, $patientRef);
        $this->assertContentRelationship($link, $principal, $tenantId);
        $publications = PatientTreatmentPlanPublication::query()->whereNull('revoked_at')
            ->whereHas('plan', fn ($query) => $query->where('patient_id', $patient->id)->whereIn('status', ['active', 'completed']))
            ->orderByDesc('published_at')->get();
        $this->audit->record('patient.treatment_plans.viewed', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return $publications->map(fn (PatientTreatmentPlanPublication $publication) => [
            'publication_ref' => $publication->public_id, 'version' => $publication->version,
            'published_at' => $publication->published_at?->toISOString(), ...$publication->snapshot,
        ])->values()->all();
    }

    public function intakeForm(PatientPrincipal $principal, int $tenantId, string $patientRef): array
    {
        [$link] = $this->patients->resolve($principal, $tenantId, $patientRef);
        $this->assertContentRelationship($link, $principal, $tenantId);
        $this->audit->record('patient.intake_form.viewed', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return [
            'form_version' => self::FORM_VERSION, 'consent_version' => self::CONSENT_VERSION,
            'consent_text' => self::CONSENT_TEXT,
            'fields' => [
                ['name' => 'medical_conditions', 'type' => 'text', 'required' => false, 'max_length' => 10000],
                ['name' => 'allergies', 'type' => 'string_list', 'required' => false, 'max_items' => 50, 'item_max_length' => 200],
                ['name' => 'medications', 'type' => 'string_list', 'required' => false, 'max_items' => 50, 'item_max_length' => 200],
                ['name' => 'dental_concerns', 'type' => 'text', 'required' => false, 'max_length' => 5000],
                ['name' => 'emergency_contact_name', 'type' => 'text', 'required' => false, 'max_length' => 255],
                ['name' => 'emergency_contact_phone', 'type' => 'phone', 'required' => false, 'max_length' => 32],
            ],
        ];
    }

    public function submitIntake(PatientPrincipal $principal, int $tenantId, string $patientRef, array $input): array
    {
        $allowed = ['consent_version', 'consent_acknowledged', 'idempotency_key', 'responses'];
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['intake' => ['Unsupported intake fields were supplied.']]);
        }
        $data = Validator::make($input, [
            'consent_version' => ['required', 'in:'.self::CONSENT_VERSION],
            'consent_acknowledged' => ['required', 'accepted'],
            'idempotency_key' => ['required', 'string', 'max:100', 'regex:/\A[A-Za-z0-9._:-]+\z/'],
            'responses' => ['required', 'array', 'min:1'],
            'responses.medical_conditions' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'responses.allergies' => ['sometimes', 'array', 'max:50'],
            'responses.allergies.*' => ['required', 'string', 'max:200'],
            'responses.medications' => ['sometimes', 'array', 'max:50'],
            'responses.medications.*' => ['required', 'string', 'max:200'],
            'responses.dental_concerns' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'responses.emergency_contact_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'responses.emergency_contact_phone' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/\A\+?[0-9 ()-]{7,32}\z/'],
        ])->validate();
        if (array_diff(array_keys($data['responses']), ['medical_conditions', 'allergies', 'medications', 'dental_concerns', 'emergency_contact_name', 'emergency_contact_phone']) !== []) {
            throw ValidationException::withMessages(['responses' => ['Unsupported intake response fields were supplied.']]);
        }
        $payloadHash = hash('sha256', json_encode([$data['responses'], $data['consent_version']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return DB::transaction(function () use ($principal, $tenantId, $patientRef, $data, $payloadHash): array {
            [$link, $patient] = $this->patients->resolve($principal, $tenantId, $patientRef, true);
            $this->assertContentRelationship($link, $principal, $tenantId);
            $keyHash = hash('sha256', $data['idempotency_key']);
            $existing = PatientIntakeSubmission::query()->where('patient_principal_link_id', $link->id)->where('idempotency_hash', $keyHash)->lockForUpdate()->first();
            if ($existing !== null) {
                abort_unless(hash_equals($existing->payload_hash, $payloadHash), 409, 'The intake idempotency key was already used for different responses.');

                return $this->intakeSummary($existing);
            }
            $submission = new PatientIntakeSubmission;
            $submission->forceFill([
                'public_id' => (string) Str::uuid(), 'patient_id' => $patient->id,
                'patient_principal_id' => $principal->id, 'patient_principal_link_id' => $link->id,
                'form_version' => self::FORM_VERSION, 'consent_version' => self::CONSENT_VERSION,
                'consented_at' => now('UTC'), 'idempotency_hash' => $keyHash, 'payload_hash' => $payloadHash,
                'answers' => $data['responses'], 'submitted_at' => now('UTC'),
            ])->save();
            $this->audit->record('patient.intake.submitted', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

            return $this->intakeSummary($submission);
        }, 3);
    }

    public function intakeHistory(PatientPrincipal $principal, int $tenantId, string $patientRef, array $input): LengthAwarePaginator
    {
        [$link] = $this->patients->resolve($principal, $tenantId, $patientRef);
        $this->assertContentRelationship($link, $principal, $tenantId);
        $page = Validator::make($input, ['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100']])->validate();
        $submissions = PatientIntakeSubmission::query()->where('patient_principal_link_id', $link->id)->orderByDesc('submitted_at')->paginate($page['per_page'] ?? 20);
        $submissions->setCollection($submissions->getCollection()->map(fn (PatientIntakeSubmission $submission) => $this->intakeSummary($submission)));
        $this->audit->record('patient.intake_history.viewed', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return $submissions;
    }

    public function documents(PatientPrincipal $principal, int $tenantId, string $patientRef): array
    {
        [$link] = $this->patients->resolve($principal, $tenantId, $patientRef);
        $this->assertContentRelationship($link, $principal, $tenantId);
        $grants = PatientDocumentAccessGrant::query()->with('document')
            ->where('patient_principal_link_id', $link->id)->where('patient_id', $link->patient_id)
            ->whereNull('revoked_at')->where('expires_at', '>', now('UTC'))
            ->whereHas('document', fn ($query) => $this->cleanPatientDocumentQuery($query))
            ->orderByDesc('granted_at')->get();
        $this->audit->record('patient.documents.viewed', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return $grants->map(fn (PatientDocumentAccessGrant $grant) => [
            'document_ref' => $grant->public_id, 'file_name' => $grant->document->original_filename,
            'mime_type' => $grant->document->mime_type, 'size_bytes' => $grant->document->size_bytes,
            'expires_at' => $grant->expires_at?->toISOString(),
        ])->values()->all();
    }

    public function documentGrant(PatientPrincipal $principal, int $tenantId, string $patientRef, string $grantRef): PatientDocumentAccessGrant
    {
        [$link] = $this->patients->resolve($principal, $tenantId, $patientRef);
        $this->assertContentRelationship($link, $principal, $tenantId);
        $grant = PatientDocumentAccessGrant::query()->with('document')->where('public_id', $grantRef)
            ->where('patient_principal_link_id', $link->id)->where('patient_id', $link->patient_id)
            ->whereNull('revoked_at')->where('expires_at', '>', now('UTC'))
            ->whereHas('document', fn ($query) => $this->cleanPatientDocumentQuery($query))->firstOrFail();
        $this->audit->record('patient.document.download_link_issued', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return $grant;
    }

    /** @return array{PatientDocument, resource} */
    public function downloadDocument(PatientPrincipal $principal, int $tenantId, string $patientRef, string $grantRef): array
    {
        [$link] = $this->patients->resolve($principal, $tenantId, $patientRef);
        $this->assertContentRelationship($link, $principal, $tenantId);
        $grant = PatientDocumentAccessGrant::query()->where('public_id', $grantRef)->where('patient_principal_link_id', $link->id)
            ->where('patient_id', $link->patient_id)->whereNull('revoked_at')->where('expires_at', '>', now('UTC'))->firstOrFail();
        $document = PatientDocument::query()->where('patient_id', $link->patient_id)->findOrFail($grant->patient_document_id);
        $this->assertCleanPatientDocument($document);
        $stream = $this->protection->verifiedStream($document, $this->storage->read($document));
        try {
            $this->audit->record('patient.document.downloaded', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);
        } catch (Throwable $error) {
            if (is_resource($stream)) {
                fclose($stream);
            }
            throw $error;
        }

        return [$document, $stream];
    }

    private function cleanPatientDocumentQuery($query): void
    {
        $query->whereNull('clinical_note_id')->whereNull('archived_at')->whereNull('deleted_at')->whereNull('purged_at')
            ->whereHas('versionRecord', fn ($version) => $version->where('scan_status', 'clean')->whereHas('series', fn ($series) => $series->where('owner_scope', 'patient')->where('classification', 'clinical')))
            ->whereHas('versionRecord', fn ($version) => $version->whereExists(fn ($state) => $state->selectRaw('1')->from('document_protections as protection')
                ->whereColumn('protection.version_id', 'document_versions.id')->where('protection.quarantined', false)->where('protection.purge_state', 'retained')));
    }

    private function assertCleanPatientDocument(PatientDocument $document): void
    {
        $this->protection->assertReadable($document);
        $version = $this->protection->version($document);
        abort_unless($document->clinical_note_id === null && $document->archived_at === null && ! $document->trashed() && $version->scan_status === 'clean'
            && $version->series->owner_scope === 'patient' && $version->series->classification === 'clinical', 404);
    }

    private function assertContentRelationship(PatientPrincipalLink $link, PatientPrincipal $principal, int $tenantId): void
    {
        if ($link->relationship_type === 'guardian' && ! in_array($link->authority_type, ['parent', 'legal_guardian', 'court_order'], true)) {
            $this->audit->record('patient.content.accessed', 'denied', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id, 'reason' => 'guardian_authority']);
            abort(403, 'Verified guardian authority is required.');
        }
    }

    private function intakeSummary(PatientIntakeSubmission $submission): array
    {
        return [
            'submission_ref' => $submission->public_id, 'form_version' => $submission->form_version,
            'consent_version' => $submission->consent_version, 'consented_at' => $submission->consented_at?->toISOString(),
            'submitted_at' => $submission->submitted_at?->toISOString(), 'responses' => $submission->answers,
        ];
    }
}
