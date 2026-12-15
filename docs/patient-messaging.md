# Patient conversations and device registration

The patient API uses the authenticated patient principal, tenant resolved by patient auth middleware, and the active patient relationship link. A patient or verified guardian can access a conversation only when its patient matches that link. Conversation writes also recheck that the clinic is active, the thread is not archived, and every active staff participant still has `messaging.patient.view`; at least one recipient must have `messaging.patient.send`. The client cannot choose tenant, patient, guardian, sender, or recipient IDs.

| Method and path | Purpose |
| --- | --- |
| `GET /api/patient/v1/patients/{patientRef}/conversations` | List the linked patient's conversations |
| `GET /api/patient/v1/patients/{patientRef}/conversations/{thread}` | Read one linked conversation |
| `GET /api/patient/v1/patients/{patientRef}/conversations/{thread}/messages` | Read redaction-aware messages |
| `POST /api/patient/v1/patients/{patientRef}/conversations/{thread}/messages` | Send an idempotent in-app message |
| `POST /api/patient/v1/patients/{patientRef}/devices` | Register an Expo token and explicitly opt in to one event |
| `DELETE /api/patient/v1/patients/{patientRef}/devices/{deviceRef}` | Revoke the relationship-scoped device subscription |

Every response is private and `no-store`. Patient messages use the existing `MessagingService` renderer and governance redaction. Patient principal attribution is stored separately from staff actors and hidden from API serialization. Access, sends, opt-in and revocation are audited. Writes reject unexpected fields, and message requests use idempotency keys and per-principal/thread rate limits.

## Push status

No approved delivery provider or credentials are configured in this repository. Token registration therefore stores the token encrypted, indexes it by an HMAC, and records explicit opt-in to `conversation.message_received`; the API returns `push_status: opted_in_delivery_deferred` and `delivery_enabled: false`. Revocation remains available. No external push is sent, and no dispatch payload or deduplication worker is activated. When an approved provider is configured, delivery must recheck the active tenant, patient link, device, subscription and recipient authorization at dispatch, use deduplication, and send only a generic notification without message content or staff-to-staff data.

The additive contract is [patient-messaging.openapi.json](patient-messaging.openapi.json). PostgreSQL feature coverage is in `tests/Feature/PatientMobileMessagingTest.php` and migration rollback ordering in `tests/Feature/TenantMigrationTest.php`.

Parent milestone: [P7-M4 patient messaging and push notifications](https://trello.com/c/awctUD7L/121-p7-m4p1-build-patient-messaging-and-push-notifications). This BE change does not close the milestone; the FE task and P7 release sign-off remain separate acceptance work.
