# P7-M0 backend feature coverage and evidence

Baseline: `03aefc5caa32af5b271b726aaab2798e43e5ecf8`
Design: [ADR-005: Patient identity and mobile API security](architecture/ADR-005-patient-identity-and-mobile-api-security.md)

This is a design and code-audit milestone. The proposed patient endpoints below are not implemented or listed as available in `docs/openapi.yaml`. “Specified” means the ADR records the required backend behavior for later P7 implementation; it does not claim runtime coverage.

| P7-M0 requirement | Current backend evidence | Finding | M0 result / follow-up |
|---|---|---|---|
| Separate patient identity from staff | `app/Models/User.php`; `app/Http/Controllers/Api/TokenController.php`; `routes/api.php`; `config/auth.php` | `auth/token` creates Sanctum tokens for staff `User`; current business API uses `auth:sanctum`. No patient principal/provider/routes exist. | Specified separate `PatientPrincipal`, provider/guard, credentials, and patient-only session lifecycle. M1 must verify bearer token rejection across guards before routes are enabled. |
| Tenant and clinic resolution | `app/Tenancy/TenantResolver.php`; `app/Http/Middleware/ResolveTenant.php`; `app/Tenancy/TenantContext.php`; `app/Models/Concerns/BelongsToTenant.php` | Existing resolution is based on active staff `tenant_user` membership. Patient rows and related resources are tenant scoped; this is not a patient record grant. | Specified patient resolver based on active, verified `(principal, tenant, patient, relationship)` links. Client clinic IDs are selectors only. |
| Patient record authorization | `app/Policies/PatientPolicy.php`; `app/Policies/TaskPolicy.php`; `app/Http/Controllers/Api/PatientController.php`; `app/Providers/AuthServiceProvider.php` | Policies grant staff role/permission access and do not link a login to a patient row. Existing staff controllers return clinical data and cannot be reused as patient APIs. | Specified live record-level authorization and allowlisted patient resources, with cross-tenant and same-tenant cross-patient negative cases. |
| Guardian/dependent verification and revocation | No patient principal relationship model/table exists in the baseline. `patient_contacts` is contact data/verification, not guardian legal authority. | No legal relationship lifecycle, clinic-specific verification, expiry, revocation, or age-transition behavior. | Specified clinic-side invitation, explicit verification, pending/active/suspended/revoked/expired states, immediate revocation, and fail-closed age-transition review. Jurisdiction policy remains a release prerequisite. |
| Consent and patient attribution | `app/Services/CommunicationConsentService.php`; `app/Models/CommunicationConsent.php`; `database/migrations/2026_11_11_000002_create_communication_consent_history.php` | Consent writes are staff-authorized. The schema can label a patient record as the capture actor but does not identify the authenticated principal or verified guardian. | Specified typed principal/link attribution while retaining the patient as consent subject and immutable consent history. |
| Audit | `app/Services/AuditLogService.php`; `app/Models/AuditLog.php`; `database/migrations/2026_10_17_000002_create_audit_logs_table.php` | Append-only audit records capture action/resource, actor ID, time, request metadata, IP, and user agent. Actor ID is staff-shaped; no typed patient principal. | Specified typed actor attribution and no sensitive-token/content logging. Migration must preserve interpretation of historical staff entries. |
| API endpoint/response/permission contract | `routes/api.php`; `docs/openapi.yaml`; existing patient, document, insurance, payment, treatment, and messaging controllers/resources | Existing patient-domain routes are staff APIs. No `/api/patient/v1` endpoints are present in the baseline OpenAPI or route table. | Proposed M1–M6 endpoint, response-projection, and authorization matrix is recorded in ADR-005; endpoints remain explicitly unimplemented. |
| Required migration/design evidence | Existing tenant and consent migrations; ADR-005 migration table | No patient-login or patient-record grant schema exists. | Recorded principal, relationship, enrollment challenge, token/reset isolation, audit attribution, and consent attribution migration requirements and order. |

## M0 completion evidence

- [x] Audited staff Sanctum token issue/revoke path, route middleware, auth provider, and tenant resolver.
- [x] Audited patient/task policy behavior, tenant record scoping, patient/contact representation, consent, and audit attribution.
- [x] Documented patient principal/session separation, clinic-specific patient and guardian grants, verification, revocation, multi-clinic behavior, and age-transition gate.
- [x] Published a proposed endpoint/response/authorization matrix and migration plan in ADR-005.
- [x] Recorded actual baseline support separately from proposed future behavior; no mobile endpoint is claimed as implemented.
- [ ] Runtime/PostgreSQL security tests: deferred to M1 and later implementation milestones because M0 changes documentation only.
- [ ] Jurisdiction and guardian legal-authority policy: external decision required before enabling patient/guardian access.
- [ ] Mobile frontend/API integration: outside this BE artifact and not included in this work.
