# Staff notifications API

The staff inbox belongs to the authenticated recipient in one active clinic. Use Sanctum and select the clinic with `X-Tenant-Id` when the user has multiple active memberships. [OpenAPI contract](staff-notifications.openapi.json) · [Postman requests](postman/staff-notifications.postman_collection.json)

| Request | Success data | Exact grants |
| --- | --- | --- |
| `GET /api/staff-notifications?filter=all&page=1&per_page=25` | An array of `id`, `type`, `target`, `created_at` and nullable `read_at` objects. Pagination is under `meta.pagination`. | `staff_notifications.view` |
| `GET /api/staff-notifications/unread-count` | `{ "unread_count": 3 }` | `staff_notifications.view` |
| `GET /api/staff-notifications/preferences` | The authenticated staff member's event preferences for the active clinic. | `staff_notifications.view` |
| `PUT /api/staff-notifications/preferences` | `{ "preference": { "event": "appointment.activity", "channel": "in_app", "enabled": false } }` | `staff_notifications.view` |
| `POST /api/staff-notifications/{id}/read` | `{ "id": 41, "read_at": "2026-12-03T14:00:00.000000Z" }` | Both inbox grants |
| `POST /api/staff-notifications/read-all` | `{ "marked_count": 2, "unread_count": 1 }` | Both inbox grants |

The write grant is `staff_notifications.mark_read`. Use `filter=all` or `unread`, a page starting at 1, and `per_page` from 1 to 50. Defaults are shown above. The feed sorts by creation time and ID descending. Both POSTs take an empty request. A single read preserves the first UTC timestamp on replay. Bulk read uses the update statement's PostgreSQL snapshot for its cutoff and recomputes the visible unread count afterward. An arrival after the cutoff can appear in that count.

Preferences are owned by the authenticated recipient and scoped to the active clinic, event type and channel. The only implemented staff channel is `in_app`; push and other external staff channels are deferred. Missing preference rows mean enabled, preserving existing delivery behavior. `PUT` accepts `{ "event": "task.assigned", "channel": "in_app", "enabled": false }` and records an audit only when the effective value changes. Disabling an event prevents future inbox rows for that recipient and event; previously created rows and their read state remain available. Re-enabling restores future rows. Patient email/SMS consent is separate and continues to use the append-only communication consent API.

Every item returns a generic `type` and a `target` with `kind` and numeric `id`. The destination reauthorizes access. Clients should show a generic unavailable state if the destination returns 403 or 404. Opening a target leaves read state untouched. Single-read requests for invisible or missing notifications return the same 404. Missing inbox grants or clinic membership return 403.

## Feature coverage

| Type | Source and recipient | Target and live visibility |
| --- | --- | --- |
| `appointment.activity` | Existing M1 appointment records and synthetic fixtures. | `appointment`, `GET /api/appointments/{id}`. Requires exact `appointments.view` and an appointment in the active clinic for the original patient. |
| `message.received` | The first successful send of a new internal message. Each original staff recipient must have the exact inbox view grant, active thread participation and effective internal messaging view. The sender, admin recipients, patient conversations, corrections and redactions do not generate alerts. | `conversation_thread`, `GET /api/conversation-threads/{id}`. Requires ongoing participation, internal messaging view and a non-admin recipient. |
| `task.assigned`, `task.reassigned` | Creating an open task or changing its assignee while open. Notify the new assignee. A simultaneous due-date change produces one reassignment alert. | `task`, `GET /api/tasks/{id}`. Requires current assignment, exact `tasks.view` and exact `patients.view` when the task links a patient. |
| `task.due_date_changed` | The calendar due date changes while the task is open and the assignee stays the same. Notify that assignee. Self-assignment and self-edits produce no task alert. | Same task target and checks. A change of assignee or patient/appointment context invalidates previous assignment alerts while retaining their records. |

The inbox exposes no conversation subjects or bodies, task descriptions, patient identifiers or due dates. Message occurrences use the persisted message ID. Task occurrences use a monotonic revision written under the task row lock, independently of the patient reminder revision. PostgreSQL guards enforce tenant-qualified source/recipient relationships and immutable identifiers. The source write, inbox rows and creation audits commit together. Existing email/SMS dispatch, consent and patient-reminder rules continue through the outbound services.

Apply the M2 schema migration before running the updated API. M2 uses the existing inbox grants and adds no backfill. For initial M1 setup, `php artisan db:seed --class=PermissionSeeder` registers the exact inbox grants for explicit assignment. For manual Postman use, select a disposable clinic and supply a scoped bearer token and fixture notification ID. Set `allow_read_writes=true` to run the read transitions.

## P6-M5 feature coverage

| Requirement | Existing behavior or new coverage |
| --- | --- |
| Recipient/event/channel preferences | `StaffNotificationApiTest::test_event_preferences_are_self_owned_audited_and_apply_to_future_in_app_alerts`; defaults remain enabled, opt-out blocks future rows, re-opt-in restores them, and prior rows remain. Only `in_app` is implemented. |
| Tenant scope and audit | `StaffNotificationApiTest::test_preferences_are_tenant_scoped_and_require_the_exact_inbox_view_grant`; per-tenant state, exact inbox permission, self ownership and change-only audit are enforced. |
| Patient opt-out and consent | `CommunicationConsentDeliveryTest` and `PatientEngagementTest` verify contact revocation, event authorization and versioned consent checks before send/retry. |
| Durable deduplication | `ClinicCommunicationsTest::test_manual_payment_queues_both_channels_once_and_does_not_send_in_request`, `PatientEngagementTest::test_booking_confirmation_reminder_timing_and_idempotency`, plus unique database occurrence constraints. |
| Retry, ambiguity, terminal states and recovery | `ClinicCommunicationsTest::test_retry_backoff_exhaustion_and_safe_failure_history`, `test_ambiguous_provider_errors_and_interrupted_workers_never_automatically_resend`, and `test_revoked_actor_and_changed_configuration_stop_queued_delivery`. |
| Concurrent worker processing | `StaffNotificationConcurrencyTest` and the delivery claim/unique-key checks in `ClinicCommunicationsTest`. |
| Provider configuration | `CommunicationConfigurationService` validates tenant settings, encrypted configuration storage, and the restricted provider registry; tests cover tenant-specific sender configuration and credential isolation. |
