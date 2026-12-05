# Staff notifications API

The staff inbox belongs to the authenticated recipient in one active clinic. Use Sanctum and select the clinic with `X-Tenant-Id` when the user has multiple active memberships. [OpenAPI contract](staff-notifications.openapi.json) · [Postman requests](postman/staff-notifications.postman_collection.json)

| Request | Success data | Exact grants |
| --- | --- | --- |
| `GET /api/staff-notifications?filter=all&page=1&per_page=25` | An array of `id`, `type`, `target`, `created_at` and nullable `read_at` objects. Pagination is under `meta.pagination`. | `staff_notifications.view` |
| `GET /api/staff-notifications/unread-count` | `{ "unread_count": 3 }` | `staff_notifications.view` |
| `POST /api/staff-notifications/{id}/read` | `{ "id": 41, "read_at": "2026-12-03T14:00:00.000000Z" }` | Both inbox grants |
| `POST /api/staff-notifications/read-all` | `{ "marked_count": 2, "unread_count": 1 }` | Both inbox grants |

The write grant is `staff_notifications.mark_read`. Use `filter=all` or `unread`, a page starting at 1, and `per_page` from 1 to 50. Defaults are shown above. The feed sorts by creation time and ID descending. Both POSTs take an empty request. A single read preserves the first UTC timestamp on replay. Bulk read uses the update statement's PostgreSQL snapshot for its cutoff and recomputes the visible unread count afterward. An arrival after the cutoff can appear in that count.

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
