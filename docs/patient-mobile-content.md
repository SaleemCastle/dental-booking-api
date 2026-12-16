# Patient mobile clinical content

## Patient endpoints

All mobile endpoints use a patient bearer token, the existing `patient.tenant` clinic resolver, an active patient relationship, and private/no-store responses. Patient references are the active relationship's UUID; clinic, patient, guardian, document and plan IDs from a client are never used to establish authority.

| Method | Path | Behavior |
| --- | --- | --- |
| GET | `/api/patient/v1/patients/{patientRef}/treatment-plans` | Lists only active or completed treatment plans that clinic staff explicitly published. The response is an encrypted-at-rest, immutable publication snapshot; plan notes, patient IDs and database IDs are omitted. Drafts and revoked snapshots are hidden. Any plan/item edit revokes the prior publication; staff must publish the changed plan again. |
| GET | `/api/patient/v1/patients/{patientRef}/intake/form` | Returns the server-owned `patient-intake-v1` fields and consent text version `patient-intake-consent-v1`. |
| POST | `/api/patient/v1/patients/{patientRef}/intake/submissions` | Accepts only the current consent version, affirmative consent, an idempotency key, and allowlisted responses. Submission history is append-only and encrypted at rest. Matching retries return the original submission; key reuse with different answers conflicts. |
| GET | `/api/patient/v1/patients/{patientRef}/intake/submissions` | Returns submissions made through this specific relationship. |
| GET | `/api/patient/v1/patients/{patientRef}/documents` | Lists only clean, patient-owned clinical documents that were explicitly shared to this exact relationship and have an unexpired grant. |
| POST | `/api/patient/v1/patients/{patientRef}/documents/{documentRef}/download-link` | Issues a signed download URL valid for at most five minutes and never past the grant expiry. |
| GET | `/api/patient/v1/patients/{patientRef}/documents/{documentRef}/download` | Streams the private object after rechecking the signature, patient bearer token, current relationship, grant, document ownership, scan verdict and purge/quarantine state. The URL is not a replacement for authentication. |

Intake responses support `medical_conditions`, `allergies`, `medications`, `dental_concerns`, `emergency_contact_name`, and `emergency_contact_phone`. The endpoint rejects unknown fields and client-supplied patient/tenant/version metadata. Consent confirms the responses are accurate to the patient's knowledge and allows sharing them with this clinic for care planning; it is not treatment consent.

Guardians must have an active verified `parent`, `legal_guardian`, or `court_order` relationship for these content endpoints. Each document grant is bound to one relationship, preventing one dependent's grant from being reused through another dependent. Downloads require both the still-valid signed URL and patient authentication.

## Staff controls

- `POST /api/treatment-plans/{plan}/patient-publication` publishes a safe snapshot for an active/completed plan with items. `DELETE` revokes that publication. Existing clinical plan update permissions are enforced again in the workflow.
- `POST /api/patients/{patient}/documents/{document}/patient-access` accepts `patient_ref` and a future `expires_at` no more than 30 days away. It requires the explicit `patient_documents.share` permission and clinic Admin role, checks the exact patient relationship and a clean, patient-owned clinical document, and rejects note-linked, archived, quarantined, unscanned, insurance, deleted or purged documents.
- `DELETE /api/patients/{patient}/documents/{document}/patient-access/{grant}` revokes the grant. Grant and publication records retain audit history; they cannot be deleted.
- `GET /api/patients/{patient}/intake-submissions` and `GET /api/patients/{patient}/intake-submissions/{submissionRef}` let Admins and Dentists with `patient_intake.view` review submitted responses. Responses are decrypted only for this clinic-scoped read and the view is audited.

The backend does not expose unpublished clinical notes, treatment-plan drafts, arbitrary storage paths, provider URLs, or patient documents through static/public storage. The selected document storage remains private; these endpoints stream content after each authorization check. Raw form answers, consent text, filenames, object keys and document bytes are excluded from audit metadata.

## Audit and integrity

Patient reads, submissions, download-link issuance and downloads use `patient_auth_events`, with only the active relationship reference in allowlisted metadata. Staff publication, revocation, grant and intake-review events use the existing append-only clinic audit log without clinical content. PostgreSQL guards bind intake/grant rows to active clinic-scoped relationships and documents, retain append-only submissions and history, and constrain publication revocation to a one-way state change. The migration refuses rollback after patient content/access history exists.
