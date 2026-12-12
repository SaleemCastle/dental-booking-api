# P6-M6 Backend Release Readiness

## Result

The focused PostgreSQL verification passes after fixing one P6-M2 internal-message notification defect. Compose now runs migrations as a one-shot release service and starts the scheduler separately. Render's required pre-deploy and background worker commands are documented. PostgreSQL 16 CI must still pass before release. No merge or deployment was performed.

## Review scope

Reviewed the merged P6-M1 through P6-M5 notification, patient-engagement, operational-alert, and delivery-reliability paths, including their migrations, constraints, tests, provider registry, scheduler, and container startup.

The branch `feat/p6-m6-backend-release-readiness` started from `main` at `b961c11`, which matched `origin/main` at review start.

### Implemented and verified

- **Tenant and recipient isolation:** inbox rows are scoped to the active clinic and recipient; source access is rechecked against current clinic membership and current permissions.
- **Authorization and data integrity:** exact permission checks, PostgreSQL source/recipient guards, immutable occurrence fields, unique event keys, and tenant-qualified relationships are covered.
- **Revocation and preferences:** membership/grant revocation hides inbox events; patient consent and contact authorization are rechecked before delivery; staff event preferences are recipient- and clinic-scoped.
- **Read consistency and idempotency:** single-read replay preserves the first timestamp; bulk-read cutoff/count semantics, duplicate event suppression, and delivery claim locking are covered.
- **Scheduling behavior:** appointment/task reminders suppress obsolete, cancelled, completed, or late sends. The application registers `communications:work` every minute, conversation archival daily, and inventory expiry reconciliation at 06:00.
- **Delivery reliability:** bounded retry/backoff, provider acceptance tracking, unknown outcomes, stale-worker recovery, and audit history are covered. Uncertain sends become `unknown` and are never automatically resent.
- **Transactions and audits:** source writes, inbox/outbox rows, and audit entries roll back together when a dependent write fails.
- **Migrations:** a fresh migration run completed through `2026_12_07_000001_create_staff_notification_preferences` on a disposable PostgreSQL 19 cluster.
- **Release and scheduler startup:** migrations, opt-in seeders and provisioning are isolated in `docker/release.sh`; the HTTP startup no longer migrates. Compose gates API and scheduler startup on successful release completion and runs `schedule:work` in its own service.

### Missing or intentionally deferred

- **Staff push notifications are intentionally deferred.** P6-M5 preferences currently support only `in_app`; the provider registry supports `smtp` and `twilio` for the clinic communications outbox. There is no staff push provider or push delivery path.
- **Live SMTP/Twilio acceptance was not exercised.** Per the no-external-messages constraint, verification used test fakes and array mail only; verify provider credentials and sandbox delivery separately before enabling an external channel.
- **Render service settings remain operator-applied.** Use the documented `/usr/local/bin/release-laravel` pre-deploy command and one background worker running `php artisan schedule:work`. This PR changes repository configuration and documentation only; it does not change a live Render service.
- **PostgreSQL 16 CI remains a release gate.** This environment had PostgreSQL 19; the repository workflow targets PostgreSQL 16. No CI run was triggered from this review.

## Defect found and corrected

`StaffNotificationInbox::recordInternalMessage()` passed `type` as insert attributes, while the shared recorder reads it from the occurrence key to evaluate preferences. Internal staff-message sends therefore returned HTTP 500; the audit rollback test also failed before reaching its injected audit error. The type now belongs to the deduplication key. The fix is limited to that call site.

## Reproducible evidence

The tests used a newly initialized, empty local PostgreSQL 19 cluster on port `55432`, with `APP_ENV=testing`, array mail, synchronous queues, and test fakes. The developer database `dental_booking_local` was not used. No live patient data or external messages were involved. The temporary cluster was stopped and removed after verification. These tests migrate/reset their target schema; reruns must use a disposable database.

Focused command (set the PostgreSQL variables to a disposable database before running):

```powershell
$env:APP_ENV='testing'
$env:DB_CONNECTION='pgsql'
$env:DB_HOST='127.0.0.1'
$env:DB_PORT='55432'
$env:DB_DATABASE='postgres'
$env:DB_USERNAME='postgres'
$env:DB_PASSWORD=''
$env:DATABASE_URL=''
$env:MAIL_MAILER='array'
$env:QUEUE_CONNECTION='sync'
$env:CACHE_DRIVER='array'
$env:HANDYPAY_PROVISION_ENABLED='false'
.\vendor\bin\phpunit --testdox `
  tests\Feature\Api\StaffNotificationApiTest.php `
  tests\Feature\Api\StaffNotificationEventsTest.php `
  tests\Feature\StaffNotificationConcurrencyTest.php `
  tests\Feature\Api\OperationalStaffAlertsPostgresTest.php `
  tests\Feature\PatientEngagementTest.php `
  tests\Feature\ClinicCommunicationsTest.php
```

Result after the fix: **57 tests, 541 assertions, all passed**. The initial run identified the defect above (1 failure, 1 error); all five `StaffNotificationEventsTest` cases then passed, followed by the complete focused suite. A separate `php artisan migrate:fresh --force` completed all migrations on the same disposable cluster. `php artisan schedule:list` showed the three scheduled jobs listed above. `docker compose config --quiet` and `sh -n docker/start.sh docker/release.sh` also passed without starting services.

## Release recommendation

**Conditional hold.** The application paths in the focused scope pass PostgreSQL integration checks after the narrow fix. Compose and documented Render flows now provide one release migration step and a single scheduler process. Require the PostgreSQL 16 CI workflow to pass and apply the documented Render service settings before production release. Treat push delivery as out of scope until a provider, permission/consent model, and delivery tests are implemented.
