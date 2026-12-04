# Staff notifications API

P6-M1 gives staff a clinic-scoped inbox for their own notifications. Use Sanctum and select the clinic with `X-Tenant-Id` when the user has multiple active memberships. Use [OpenAPI](staff-notifications.openapi.json) as the wire contract and keep the [Postman requests](postman/staff-notifications.postman_collection.json) in sync with it.

| Request | Success data | Exact grants |
| --- | --- | --- |
| `GET /api/staff-notifications?filter=all&page=1&per_page=25` | An array of `id`, `type`, `target`, `created_at` and nullable `read_at` objects. Pagination is under `meta.pagination`. | `staff_notifications.view` |
| `GET /api/staff-notifications/unread-count` | `{ "unread_count": 3 }` | `staff_notifications.view` |
| `POST /api/staff-notifications/{id}/read` | `{ "id": 41, "read_at": "2026-12-03T14:00:00.000000Z" }` | Both inbox grants |
| `POST /api/staff-notifications/read-all` | `{ "marked_count": 2, "unread_count": 1 }` | Both inbox grants |

The write grant is `staff_notifications.mark_read`. Use `filter=all` or `unread`, a page starting at 1, and `per_page` from 1 to 50. Defaults are shown above. The feed sorts by creation time and ID descending. Both POSTs take an empty request. A single read preserves the first UTC timestamp on replay. Bulk read uses the update statement's PostgreSQL snapshot for its cutoff and recomputes the visible unread count afterward. An arrival after the cutoff can appear in that count.

M1 exposes only `type: "appointment.activity"` and `target: { "kind": "appointment", "id": 17 }`. Visibility requires exact `appointments.view` and the live same-clinic appointment for the original patient. The client opens the target through `GET /api/appointments/{id}` and handles a destination 403 or 404 with a generic unavailable state. Opening the target leaves read state untouched. Single-read requests for an invisible or missing row return the same 404. Missing inbox grants or clinic membership return 403.

For rollout, apply the migration, run `php artisan db:seed --class=PermissionSeeder` to register the two inbox permissions, and assign them explicitly to the intended clinic roles. The catalog seeds neither inbox grant onto roles automatically. M1 has no live producers. The feature tests create synthetic rows through the internal appointment recorder. For manual Postman use, select a disposable fixture clinic and supply a scoped bearer token and a known recipient notification ID. Set `allow_read_writes=true` to run the two read transitions. The collection contains no populated credentials.
