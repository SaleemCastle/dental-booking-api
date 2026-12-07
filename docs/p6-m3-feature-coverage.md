# P6-M3 backend appointment and follow-up notifications

## Scope and implementation

Appointment and task workflows reuse the existing transactional notification outbox, scheduler worker, configured email/SMS providers, recipient selection, consent ledger, and audit trail. No new queue or provider is introduced. Provider calls remain in `communications:work`; enabling an event does not backfill old source records.

The verified gap addressed here was overdue task reminder delivery. A pending task reminder is now suppressed with `notification_stale` when the worker reaches it at least 24 hours after its explicit `patient_reminder_at`. Suppression is audited. Appointment reminders already stop at the appointment start; cancellation, rescheduling, source revision, contact authorization, consent, retry, and tenant checks already existed and are retained.

## Requirement coverage

| Requirement | Implementation / contract | Focused coverage |
| --- | --- | --- |
| Booking and rescheduling | `AppointmentWorkflow` writes source and outbox in one transaction; source revisions invalidate old pending/retry deliveries. | `PatientEngagementTest::test_booking_confirmation_reminder_timing_and_idempotency`, `test_reschedule_and_cancellation_suppress_obsolete_messages` |
| Cancellation and superseded reminders | Workflow suppresses unsent appointment and linked task reminders; worker revalidates source state before send. | `test_reschedule_and_cancellation_suppress_obsolete_messages`, `test_late_appointment_reminders_and_cancelled_appointment_task_reminders_are_suppressed` |
| Follow-up reminders | Explicit future `patient_reminder_at`, patient, open task, configured event and authorized contact are required. Task descriptions are not included in templates. | `test_task_reminders_require_explicit_configuration_and_cancel_on_completion_or_deletion`, `test_task_reminder_delivery_retries_and_does_not_expose_task_contents`, `test_task_reminder_normalizes_timezone_and_replaces_changed_timing` |
| Late-send cutoff | Task reminders at least 24 hours late become `suppressed` with `notification_stale`; appointment reminders are checked against appointment start. | `test_task_reminder_is_suppressed_when_worker_is_at_least_24_hours_late`, `test_late_appointment_reminders_and_cancelled_appointment_task_reminders_are_suppressed` |
| Consent and recipient authorization | Consent is resolved and captured for each dispatch/retry; source actor permission, membership, patient state, verified contact and event authorization are rechecked. | `CommunicationConsentDeliveryTest::test_withdrawal_before_dispatch_blocks_already_queued_delivery`, `test_retry_rechecks_consent_and_keeps_prior_attempt_decision`, `PatientEngagementTest::test_revoked_appointment_consent_before_delivery_suppresses_queued_message`, `test_contact_and_actor_revocation_are_rechecked_and_history_is_redacted` |
| Idempotency and audit integrity | Tenant/source/revision keys, locked claims, stable operation keys, revision suppression, and sanitized append-only delivery audits. | `test_booking_confirmation_reminder_timing_and_idempotency`, `ClinicCommunicationsTest::test_retry_backoff_exhaustion_and_safe_failure_history`, `test_retry_can_succeed_without_resending_accepted_messages`, `test_notification_outbox_rolls_back_with_source_and_configuration_validates_timing` |
| Clinic isolation and permission denial | Tenant scopes and database constraints protect sources/history; task and appointment APIs require exact resource permissions. | `PatientEngagementTest::test_foreign_history_and_sources_are_inaccessible`, `test_database_rejects_cross_tenant_notification_source_changes`, `AppointmentApiTest`, `TaskApiTest`, `TenantIsolationTest` |
| Safe delivery status reporting | History is paginated and excludes addresses, bodies, variables, recipient hashes and operation keys; only sanitized status/reason metadata is exposed. | `PatientEngagementTest::test_contact_and_actor_revocation_are_rechecked_and_history_is_redacted`, `ClinicCommunicationsTest::test_tenant_senders_contacts_sources_outbox_and_history_are_isolated` |

## API contract

See [patient-engagement.openapi.json](patient-engagement.openapi.json) for appointment booking/rescheduling/cancellation effects, the `patient_reminder_at` task field, and sanitized patient/appointment communication history. The contract describes outbox acceptance; it does not promise provider delivery.

## PostgreSQL verification

`PatientEngagementTest`, `CommunicationConsentDeliveryTest`, `AppointmentWorkflowTest`, `TaskApiTest`, `TenantIsolationTest`, and `CoreAuditCoverageTest` are database-driver agnostic and should be run against a disposable PostgreSQL database. The suite runs migrations and resets its configured database; never point it at a shared or production database. No backfill, live provider send, commit, merge, or deployment is part of this milestone.

Focused command:

```powershell
$env:DB_CONNECTION = 'pgsql'
$env:DB_DATABASE = 'dental_booking_p6m3_test'
php vendor/phpunit/phpunit/phpunit --filter 'PatientEngagementTest|CommunicationConsentDeliveryTest|AppointmentWorkflowTest|TaskApiTest|TenantIsolationTest|CoreAuditCoverageTest'
```
