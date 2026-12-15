# P7 patient mobile self-service (backend M2)

Parent P7-M2 milestone: [Build patient profile, insurance and consent screens](https://trello.com/c/si9GsJA0/119-p7-m2p1-build-patient-profile-insurance-and-consent-screens).

All endpoints require the patient bearer token and the `patient.tenant` middleware. The clinic is selected from the principal's active clinic relationships (or `X-Tenant-Id` when more than one clinic is available). Every operation resolves `{patientRef}` as the UUID of an active relationship belonging to that principal and selected clinic. Numeric patient IDs, `clinic_id`, `tenant_id`, and guardian IDs from the app are not accepted as authority. Guardian relationships must retain verified, unexpired legal authority.

## Endpoint and permission matrix

| Endpoint group | Required authority | Enforcement |
| --- | --- | --- |
| All routes | Active `auth:patient` session | Patient token guard; staff/Sanctum bearer tokens are not accepted |
| All routes | Active clinic selected for this principal | `patient.tenant`; server rejects client-supplied tenant, clinic, patient or guardian scope fields |
| Profile read/update, insurance, consent and contact verification | Exact active `{patientRef}` relationship in selected tenant | Principal ID + relationship UUID + tenant + active patient record are checked per request |
| Guardian access | Verified guardian authority that has not expired | Link must remain `relationship_type=guardian`, `authority_verified_at` present, active, and expiry null or in the future |
| Profile update | Address fields only | Server allowlist; no patient names/clinical data/emergency details/contact identity |
| Insurance read | Patient relationship only | Patient/tenant scoped list; summary fields only; no mobile write or catalog routes |
| Consent write | Patient self link or verified guardian link | New ledger row attributes actor and link server-side; database guard repeats relationship validation |
| Contact request | Patient relationship only | New encrypted contact is pending; requested events are allowlisted; only clinic staff can verify later |

## API contract

The [OpenAPI contract](p7-patient-self-service.openapi.json) covers the routes below. Responses use `ApiResponse` and `Cache-Control: private, no-store`.

| Method and path | Input | Result |
| --- | --- | --- |
| GET `/api/patient/v1/patients/{patientRef}/profile` | UUID relationship reference | Names and current mailing address only |
| PATCH `/api/patient/v1/patients/{patientRef}/profile` | One or more of `street_address`, `town`, `city` | Updated profile snapshot |
| GET `/api/patient/v1/patients/{patientRef}/insurance` | `page`, `per_page` (default 15, max 100) | Paginated provider, coverage date and latest manual verification summaries |
| GET `/api/patient/v1/patients/{patientRef}/consents` | `page`, `per_page` (default 25, max 100), optional `channel`, `purpose` | Paginated consent states, newest first |
| POST `/api/patient/v1/patients/{patientRef}/consents` | purpose, scope, channel, status, displayed `text_version` and exact `acknowledged_text` | New append-only consent version |
| POST `/api/patient/v1/patients/{patientRef}/contact-verification-requests` | `channel` (`email` or `sms`), `address`, and explicit `authorized_events` | Pending contact record; no address echoed |

Profile edits intentionally exclude legal identity, birth/sex data, clinical notes, allergies, medication, emergency contacts and appointment history. Email or phone changes cannot change a login identity or become a delivery destination immediately. A contact request creates a new encrypted but unverified contact with only the explicitly requested, allowlisted events; staff must verify it separately. Existing consent checks and clinic communication configuration still gate delivery. This route sends no verification message.

Insurance results do not expose member or policy numbers, subscriber names, private staff notes, insurer references, or write operations. The mobile API cannot create or modify the clinic insurer catalog, associations, plan data, or manual verification records. Insurance data is optional and does not imply eligibility or payment.

Consent changes append to the existing `communication_consents` ledger. The server controls source, actor attribution, relationship, timestamp, patient, and version. For self-service by the patient, attribution is `capture_actor_type=patient`; guardian decisions use `capture_actor_type=guardian` and retain both patient-principal and verified link IDs. SQL insert guards validate the link against the same tenant, patient, principal and active legal authority. Consent history omits evidence text and acknowledged wording; these remain restricted audit evidence. Recording consent never sends a message.

## Requirement coverage

| Requirement | Implementation / evidence |
| --- | --- |
| Authenticated profile read and limited edits | `PatientSelfService::profile` and `updateProfile`; `PatientMobileSelfServiceTest::test_profile_is_link_scoped_and_only_allows_low_risk_address_edits` |
| Patient and guardian ownership, tenant and live legal authority | `PatientSelfService::resolve`, `ResolvePatientTenant`, guardian consent SQL guard; `test_guardian_can_access_only_while_verified_authority_is_current` |
| Insurance association and coverage summary without privileged catalog access | `PatientSelfService::insurance`; `test_insurance_summary_is_paginated_and_never_returns_policy_identifiers` |
| Versioned consent decisions with patient/guardian attribution | `PatientSelfService::recordConsent`; migration `2026_12_15_000002_add_patient_portal_consent_attribution.php`; `test_patient_and_guardian_consents_are_versioned_and_guardian_attribution_is_explicit` |
| Contact change is re-verified before delivery | Pending, encrypted `PatientContact` with allowlisted requested events; consent and clinic configuration remain delivery gates; `test_contact_change_requires_later_clinic_verification_and_does_not_enable_delivery` |
| Pagination and endpoint/field contracts | This document and [OpenAPI JSON](p7-patient-self-service.openapi.json) |

## Explicitly deferred

The API does not change patient account email/password, legal name, date of birth, or phone identity; it does not update emergency contacts; it does not expose policy/member identifiers or allow insurance edits; and it does not trigger external verification sends. These require an explicit verified identity/contact workflow or additional product and legal policy. FE integration and release sign-off belong to the paired frontend and P7-M7 work.
