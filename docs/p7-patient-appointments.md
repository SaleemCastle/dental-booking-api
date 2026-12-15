# P7 patient appointment self-service (backend M3)

Parent milestone: [P7-M3 appointment views, requests and booking](https://trello.com/c/trSc037B/120-p7-m3p1-build-appointment-views-requests-and-booking).

## Contract and authority

Patient endpoints are under `/api/patient/v1/patients/{patientRef}` and require an active patient bearer session, selected clinic, exact active relationship UUID, active patient record, and current guardian authority. Every appointment query is additionally constrained to the resolved patient and tenant. Numeric appointment IDs are selectors only; they never grant access.

| Method and path | Behavior |
| --- | --- |
| GET `/appointments` | Paginated patient-owned summaries; optional clinic-local `from`, `to`, status, page, and per_page filters |
| GET `/appointments/{appointment}` | Patient-owned appointment summary with practitioner and service names; no notes, payment details, internal description, or other patient identifiers |
| GET `/practitioners` | Minimal clinic practitioner directory; only available when clinic self-service is enabled |
| POST `/appointment-requests` | Submit `booking`, `cancellation`, or `reschedule` request; returns `202 pending`, never creates or changes an appointment directly |
| GET `/appointment-requests` | Paginated request status for the current patient/guardian relationship |

Patient request fields are allowlisted. Booking and reschedule requests require an ISO 8601 timestamp with an explicit timezone. Booking requires a clinic practitioner ID. Cancellation and reschedule requests must target an active appointment owned by the patient. Free-form notes are limited to 500 characters and are visible to clinic staff only.

## Clinic policy and staff review

Each clinic has a `patient_appointment_policies` row. Missing policy means disabled. Self-service is disabled by default and can only be enabled by a clinic staff member with `appointments.create`. Policy records minimum notice, maximum booking horizon, and cancellation/reschedule notice windows. The API currently supports request-only booking; patients cannot pick a confirmed slot, bypass provider hours, or write appointment statuses.

Staff endpoints are `GET/PUT /api/patient-appointment-policy`, `GET /api/patient-appointment-requests`, and `POST /api/patient-appointment-requests/{requestRef}/review`. They use the selected tenant and require `appointments.view` to read policy and request queues and `appointments.create` to change policy or review requests. Queue reads also require `patients.view`. Staff review can approve or decline a pending request. Approval uses `AppointmentWorkflow`, including current tenant ownership checks, provider/room/chair locking, provider-hours validation when configured, overlap checks, audit logging, and the existing appointment engagement rules. A conflict fails approval and leaves the request pending; staff can resolve or decline it after review. No message or payment is sent by these endpoints.

Time filters and booking windows use the clinic timezone. Stored appointment timestamps and patient request timestamps are returned as ISO 8601 UTC values. Requests are not slot reservations: another staff or clinic action can claim a requested time before review, so approval revalidates availability transactionally.

## Permission and feature coverage

| Requirement | Enforcement/evidence |
| --- | --- |
| Current relationship, tenant and guardian authorization | `PatientAppointmentService::resolve` on every patient operation |
| Appointment IDOR resistance | List/detail/request target queries scope by both selected tenant and resolved patient |
| Minimal private appointment output | `appointmentSummary`; responses use `Cache-Control: private, no-store` |
| Clinic-approved self-service only | No policy row is disabled; staff policy update requires `appointments.create` |
| Pending vs confirmed distinction | Patient writes create only `patient_appointment_requests` with `pending`; only staff review invokes `AppointmentWorkflow` |
| Booking conflict and schedule checks | Staff approval delegates to `AppointmentWorkflow` and `ProviderAvailabilityService` |
| Cancellation/reschedule windows | Enforced at patient submission and rechecked at staff approval |
| PostgreSQL/API negative and request flow tests | `PatientMobileAppointmentTest` (run in CI against PostgreSQL) |

The BE does not expose availability slots or promise a requested time. A clinic must publish provider availability separately and enable the patient request policy. Direct self-booking, automatic cancellation/rescheduling, FE work, and production rollout remain out of scope.
