# P7-M7 backend security, privacy and release QA

## Result

Focused patient mobile backend QA passed against a disposable PostgreSQL 16 database. The run covered patient authentication and sessions, guardian and tenant boundaries, appointments, conversations and device-token revocation, patient billing, treatment-plan publication, intake submissions, document grants and downloads, patient insurance/document APIs, and the tenant migration round-trip.

| Run | Suites | Result |
| --- | --- | --- |
| Core patient mobile | `PatientMobileAuthTest`, `PatientMobileSelfServiceTest`, `PatientMobileAppointmentTest`, `PatientMobileMessagingTest`, `PatientBillingTest`, `PatientContentAccessTest`, `PatientEngagementTest`, `PatientEngagementMigrationTest`, `TenantMigrationTest` | 36 tests, 305 assertions, 1 skipped |
| Patient insurance and records | `PatientInsuranceIntegrationPostgresTest`, `Api/PatientInsuranceApiTest`, `Api/PatientInsuranceContractTest`, `Api/PatientDocumentApiTest`, `Api/PatientApiTest` | 70 tests, 766 assertions |
| **Total** |  | **106 tests, 1,071 assertions, 1 expected skip** |

The skipped check in `PatientEngagementMigrationTest` is explicitly SQLite-only; it verifies SQLite table-rebuild preservation. PostgreSQL instead uses in-place column changes. The PostgreSQL tenant migration round-trip ran and passed.

The test database was a temporary, non-persistent local `postgres:16-alpine` container with a dedicated database and test credentials. It was isolated from the existing local database container. The application key was generated in the test process environment; no `.env` file or production credential was used.

## Security and runtime configuration review

- Patient identity email values are encrypted; lookup hashes use HMAC with `PATIENT_PORTAL_LOOKUP_KEY`, falling back to `APP_KEY` when the dedicated key is absent. Production must set a strong, stable `APP_KEY`; a separate high-entropy `PATIENT_PORTAL_LOOKUP_KEY` is recommended to separate lookup and encryption keys. Changing either key requires a planned rotation and data migration so existing encrypted identities remain readable and lookup hashes remain usable.
- Patient invitation and password-reset delivery defaults to disabled through `PATIENT_PORTAL_DELIVERY_ENABLED=false`. No external mail provider was enabled or contacted in these tests.
- Patient device subscriptions can be recorded and revoked, but the mobile messaging service reports `delivery_enabled=false`; no push provider or credentials are activated.
- Billing tests use the fake payment provider. They verify server-calculated amounts and hosted checkout flow without contacting a live payment provider or settling an invoice from a redirect.
- Patient document downloads use private storage and short-lived signed links; the focused content tests verify grant revocation blocks the existing link. No public storage URL or arbitrary object path is returned.

## Release gates and deferred evidence

- This is backend PostgreSQL QA evidence only. Expo iOS/Android device E2E, accessibility, secure device-storage checks, and application-store privacy declarations were not part of the BE task.
- No hosted rollout, production credentials review, or production deployment was performed.
- External invitation/reset and push delivery remain disabled until approved provider configuration and credentials are supplied and independently verified.
- Production release approval remains pending the designated reviewer/owner; this report is not a production sign-off.

