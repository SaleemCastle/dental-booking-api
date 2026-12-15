# P7-M1 Backend Feature Coverage

## Delivered

- Patient accounts use a separate `patient` auth guard and hashed opaque bearer sessions. Staff Sanctum tokens and staff RBAC remain separate.
- Clinic staff with `patient_portal.invitations.manage` can create one-time enrollment challenges for a patient or guardian. Guardian authority evidence and the verifying clinic member are recorded; self-linking by demographic data is unavailable.
- Enrollment requires possession of the emailed token. Email addresses are encrypted at rest and searched through a keyed HMAC. Passwords are hashed.
- Patients can sign in, list active device sessions, rotate or revoke sessions, and recover passwords. Rotation replay revokes the token family; password reset revokes all sessions.
- Patient API clinic context is derived from active verified relationships. `X-Tenant-Id` can select only a linked active clinic; body/query tenant and patient selectors are rejected on scoped patient routes.
- Inactive principals, suspended clinics, revoked or expired links, expired guardian authority, and expired sessions do not authenticate. Login responses do not disclose whether an identity exists or is eligible.
- Authentication endpoints have independent per-IP and keyed per-identity rate limits. Auth events retain outcomes and safe metadata without storing passwords, bearer secrets, or email addresses.
- Invitations and password recovery remain disabled by default. Enable only after configuring approved mail delivery and HTTPS client URLs. No message is sent while disabled.
- OpenAPI now describes mobile auth, enrollment, clinic-scoped identity endpoints, and clinic-side invitation/revocation.

## Focused backend tests

`tests/Feature/PatientMobileAuthTest.php` covers generic login denial, inactive account denial, tenant selector spoofing, revoked relationship rejection, and token rotation replay/family revocation. The migration also installs database guards for clinic ownership, verifier membership, guardian authority requirements, immutable relationship identity, and append-only auth evidence.

## Verification status

The Laravel feature test command could not run in this isolated worktree because Composer dependencies are absent (`vendor/autoload.php` is missing). Run `php artisan test --filter=PatientMobileAuthTest` in a dependency-installed checkout and include the CI PostgreSQL migration/API job before merging. No deployment is part of this task.
