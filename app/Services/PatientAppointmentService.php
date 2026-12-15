<?php

namespace App\Services;

use App\Models\Appointment;
use App\Models\Dentist;
use App\Models\Patient;
use App\Models\PatientAppointmentPolicy;
use App\Models\PatientAppointmentRequest;
use App\Models\PatientPrincipal;
use App\Models\PatientPrincipalLink;
use App\Models\Tenant;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PatientAppointmentService
{
    public function __construct(private readonly PatientAuthAuditService $patientAudit) {}

    public function policy(int $tenantId): array
    {
        $policy = PatientAppointmentPolicy::query()->where('tenant_id', $tenantId)->first();

        return $this->policyData($policy);
    }

    public function updatePolicy(int $tenantId, array $input, User $actor): array
    {
        $data = Validator::make($input, [
            'self_service_enabled' => ['required', 'boolean'],
            'minimum_notice_hours' => ['required', 'integer', 'between:0,8760'],
            'maximum_days_ahead' => ['required', 'integer', 'between:1,365'],
            'cancellation_notice_hours' => ['required', 'integer', 'between:0,8760'],
            'reschedule_notice_hours' => ['required', 'integer', 'between:0,8760'],
        ])->validate();

        $policy = DB::transaction(function () use ($tenantId, $data, $actor): PatientAppointmentPolicy {
            $policy = PatientAppointmentPolicy::query()->where('tenant_id', $tenantId)->lockForUpdate()->first()
                ?? new PatientAppointmentPolicy(['tenant_id' => $tenantId]);
            $policy->fill($data);
            $policy->save();
            app(AuditLogService::class)->record('updated', 'patient_appointment_policies', $policy->id, $actor->id);

            return $policy;
        }, 3);

        return $this->policyData($policy);
    }

    public function appointments(PatientPrincipal $principal, int $tenantId, string $patientRef, array $input): LengthAwarePaginator
    {
        [$link, $patient] = $this->resolve($principal, $tenantId, $patientRef);
        $filters = Validator::make($input, [
            'from' => ['sometimes', 'date_format:Y-m-d'], 'to' => ['sometimes', 'date_format:Y-m-d'],
            'status' => ['sometimes', Rule::in(Appointment::STATUSES)],
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ])->validate();
        if (isset($filters['from'], $filters['to']) && $filters['from'] > $filters['to']) {
            throw ValidationException::withMessages(['to' => ['The end date must be on or after the start date.']]);
        }

        $tenant = Tenant::query()->findOrFail($tenantId);
        $timezone = $tenant->timezone ?: config('app.timezone');
        $from = isset($filters['from']) ? CarbonImmutable::parse($filters['from'], $timezone)->startOfDay()->utc()->toDateTimeString() : null;
        $to = isset($filters['to']) ? CarbonImmutable::parse($filters['to'], $timezone)->addDay()->startOfDay()->utc()->toDateTimeString() : null;
        $page = Appointment::query()->with(['dentist', 'treatment'])
            ->where('tenant_id', $tenantId)->where('patient_id', $patient->id)
            ->when($from !== null, fn ($q) => $q->where('appointment_date_time', '>=', $from))
            ->when($to !== null, fn ($q) => $q->where('appointment_date_time', '<', $to))
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->orderByDesc('appointment_date_time')->orderByDesc('id')->paginate($filters['per_page'] ?? 20);
        $page->setCollection($page->getCollection()->map(fn (Appointment $appointment) => $this->appointmentSummary($appointment)));
        $this->patientAudit->record('patient.appointments.viewed', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return $page;
    }

    public function appointment(PatientPrincipal $principal, int $tenantId, string $patientRef, int $appointmentId): array
    {
        [$link, $patient] = $this->resolve($principal, $tenantId, $patientRef);
        $appointment = Appointment::query()->with(['dentist', 'treatment'])
            ->where('tenant_id', $tenantId)->where('patient_id', $patient->id)->whereKey($appointmentId)->firstOrFail();
        $this->patientAudit->record('patient.appointment.viewed', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return $this->appointmentSummary($appointment);
    }

    public function request(PatientPrincipal $principal, int $tenantId, string $patientRef, array $input): PatientAppointmentRequest
    {
        $this->assertOnlyFields($input, ['kind', 'appointment_id', 'preferred_dentist_id', 'requested_at', 'patient_note']);
        $kind = $input['kind'] ?? null;
        $data = Validator::make($input, [
            'kind' => ['required', Rule::in(['booking', 'cancellation', 'reschedule'])],
            'appointment_id' => ['required_if:kind,cancellation,reschedule', 'prohibited_if:kind,booking', 'integer', 'min:1'],
            'preferred_dentist_id' => ['required_if:kind,booking', 'prohibited_unless:kind,booking', 'integer', 'min:1'],
            'requested_at' => ['required_if:kind,booking,reschedule', 'prohibited_if:kind,cancellation', 'date', 'regex:/\A\d{4}-\d\d-\d\dT.*(?:Z|[+-]\d\d:\d\d)\z/i'],
            'patient_note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ])->validate();
        [$link, $patient] = $this->resolve($principal, $tenantId, $patientRef);
        $policy = PatientAppointmentPolicy::query()->where('tenant_id', $tenantId)->first();
        if ($policy === null || ! $policy->self_service_enabled) {
            throw ValidationException::withMessages(['scheduling' => ['Patient appointment self-service is not enabled by this clinic.']]);
        }

        $requestedAt = isset($data['requested_at']) ? CarbonImmutable::parse($data['requested_at'])->utc() : null;
        $tenant = Tenant::query()->findOrFail($tenantId);
        if ($requestedAt !== null) {
            $this->assertWithinBookingWindow($requestedAt, $policy, $tenant);
        }

        return DB::transaction(function () use ($principal, $tenantId, $patientRef, $link, $patient, $kind, $data, $requestedAt): PatientAppointmentRequest {
            [$currentLink] = $this->resolve($principal, $tenantId, $patientRef, true);
            $policy = PatientAppointmentPolicy::query()->where('tenant_id', $tenantId)->lockForUpdate()->first();
            if ($policy === null || ! $policy->self_service_enabled) {
                throw ValidationException::withMessages(['scheduling' => ['Patient appointment self-service is not enabled by this clinic.']]);
            }
            $appointment = null;
            if (in_array($kind, ['cancellation', 'reschedule'], true)) {
                $appointment = Appointment::query()->where('tenant_id', $tenantId)->where('patient_id', $patient->id)
                    ->whereKey($data['appointment_id'])->lockForUpdate()->firstOrFail();
                if ($appointment->status !== 'scheduled') {
                    throw ValidationException::withMessages(['appointment_id' => ['Only scheduled appointments can be changed through patient self-service.']]);
                }
                $windowHours = $kind === 'cancellation' ? $policy->cancellation_notice_hours : $policy->reschedule_notice_hours;
                if ($appointment->appointment_date_time->copy()->subHours($windowHours)->isPast()) {
                    throw ValidationException::withMessages(['appointment_id' => ['The clinic policy window for this change has passed.']]);
                }
                if ($kind === 'reschedule') {
                    $this->assertWithinBookingWindow($requestedAt, $policy, Tenant::query()->findOrFail($tenantId));
                }
            }
            if ($kind === 'booking') {
                $this->assertWithinBookingWindow($requestedAt, $policy, Tenant::query()->findOrFail($tenantId));
                $dentist = Dentist::query()->where('tenant_id', $tenantId)->findOrFail($data['preferred_dentist_id']);
                if (PatientAppointmentRequest::query()->where('tenant_id', $tenantId)->where('patient_id', $patient->id)
                    ->where('kind', 'booking')->where('status', 'pending')->where('requested_at', $requestedAt)->exists()) {
                    throw ValidationException::withMessages(['requested_at' => ['A pending request already exists for this time.']]);
                }
            } else {
                $dentist = null;
                if (PatientAppointmentRequest::query()->where('tenant_id', $tenantId)->where('appointment_id', $appointment->id)
                    ->where('kind', $kind)->where('status', 'pending')->exists()) {
                    throw ValidationException::withMessages(['appointment_id' => ['A matching request is already pending.']]);
                }
            }

            $request = PatientAppointmentRequest::create([
                'public_id' => (string) Str::uuid(), 'tenant_id' => $tenantId, 'patient_id' => $patient->id,
                'patient_principal_link_id' => $currentLink->id, 'requested_by_principal_id' => $principal->id,
                'appointment_id' => $appointment?->id, 'preferred_dentist_id' => $dentist?->id,
                'kind' => $kind, 'requested_at' => $requestedAt, 'status' => 'pending',
                'patient_note' => isset($data['patient_note']) ? trim($data['patient_note']) : null,
            ]);
            $this->patientAudit->record('patient.appointment.requested', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $currentLink->public_id]);

            return $request->refresh();
        }, 3);
    }

    public function requests(int $tenantId, array $input): LengthAwarePaginator
    {
        $filters = Validator::make($input, [
            'status' => ['sometimes', Rule::in(['pending', 'approved', 'declined', 'cancelled'])],
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ])->validate();

        return PatientAppointmentRequest::query()->with(['patient', 'appointment', 'dentist'])
            ->where('tenant_id', $tenantId)->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->orderBy('created_at')->paginate($filters['per_page'] ?? 25);
    }

    public function patientRequests(PatientPrincipal $principal, int $tenantId, string $patientRef, array $input): LengthAwarePaginator
    {
        [$link, $patient] = $this->resolve($principal, $tenantId, $patientRef);
        $filters = Validator::make($input, [
            'status' => ['sometimes', Rule::in(['pending', 'approved', 'declined', 'cancelled'])],
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100'],
        ])->validate();
        $page = PatientAppointmentRequest::query()->where('tenant_id', $tenantId)->where('patient_id', $patient->id)
            ->when(isset($filters['status']), fn ($q) => $q->where('status', $filters['status']))
            ->orderByDesc('created_at')->paginate($filters['per_page'] ?? 20);
        $page->setCollection($page->getCollection()->map(fn (PatientAppointmentRequest $item) => [
            'request_ref' => $item->public_id, 'kind' => $item->kind, 'status' => $item->status,
            'requested_at' => $item->requested_at?->toISOString(), 'created_at' => $item->created_at?->toISOString(),
        ]));
        $this->patientAudit->record('patient.appointment_requests.viewed', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return $page;
    }

    public function practitioners(PatientPrincipal $principal, int $tenantId, string $patientRef): array
    {
        [$link] = $this->resolve($principal, $tenantId, $patientRef);
        $policy = PatientAppointmentPolicy::query()->where('tenant_id', $tenantId)->first();
        if ($policy === null || ! $policy->self_service_enabled) {
            throw ValidationException::withMessages(['scheduling' => ['Patient appointment self-service is not enabled by this clinic.']]);
        }
        $this->patientAudit->record('patient.practitioners.viewed', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return Dentist::query()->where('tenant_id', $tenantId)->orderBy('last_name')->orderBy('first_name')->get()
            ->map(fn (Dentist $dentist) => ['practitioner_id' => $dentist->id, 'name' => trim($dentist->first_name.' '.$dentist->last_name),
                'specialization' => $dentist->specialization])->all();
    }

    public function review(int $tenantId, string $requestRef, array $input, User $actor, AppointmentWorkflow $workflow): PatientAppointmentRequest
    {
        $data = Validator::make($input, ['decision' => ['required', Rule::in(['approve', 'decline'])]])->validate();

        return DB::transaction(function () use ($tenantId, $requestRef, $data, $actor, $workflow): PatientAppointmentRequest {
            $request = PatientAppointmentRequest::query()->where('tenant_id', $tenantId)->where('public_id', $requestRef)->lockForUpdate()->firstOrFail();
            if ($request->status !== 'pending') {
                throw ValidationException::withMessages(['request' => ['Only pending requests can be reviewed.']]);
            }
            if ($data['decision'] === 'approve') {
                $policy = PatientAppointmentPolicy::query()->where('tenant_id', $tenantId)->lockForUpdate()->first();
                if ($policy === null || ! $policy->self_service_enabled) {
                    throw ValidationException::withMessages(['scheduling' => ['Patient appointment self-service is currently disabled by this clinic.']]);
                }
                if ($request->kind === 'booking') {
                    $this->assertWithinBookingWindow($request->requested_at, $policy, Tenant::query()->findOrFail($tenantId));
                    $appointment = $workflow->create([
                        'patient_id' => $request->patient_id, 'dentist_id' => $request->preferred_dentist_id,
                        'appointment_date_time' => $request->requested_at->toIso8601String(),
                        'appointment_type' => 'patient_portal', 'description' => 'Patient requested appointment; approved by clinic.',
                        'duration_minutes' => 30,
                    ], $actor);
                    $request->appointment_id = $appointment->id;
                } elseif ($request->kind === 'cancellation') {
                    $appointment = Appointment::query()->where('tenant_id', $tenantId)->where('patient_id', $request->patient_id)->lockForUpdate()->findOrFail($request->appointment_id);
                    if ($appointment->status !== 'scheduled') {
                        throw ValidationException::withMessages(['appointment_id' => ['Only scheduled appointments can be cancelled through patient self-service.']]);
                    }
                    if ($appointment->appointment_date_time->copy()->subHours($policy->cancellation_notice_hours)->isPast()) {
                        throw ValidationException::withMessages(['appointment_id' => ['The cancellation window has passed.']]);
                    }
                    $workflow->update($appointment, ['status' => 'cancelled'], $actor);
                } else {
                    $appointment = Appointment::query()->where('tenant_id', $tenantId)->where('patient_id', $request->patient_id)->lockForUpdate()->findOrFail($request->appointment_id);
                    if ($appointment->status !== 'scheduled') {
                        throw ValidationException::withMessages(['appointment_id' => ['Only scheduled appointments can be rescheduled through patient self-service.']]);
                    }
                    if ($appointment->appointment_date_time->copy()->subHours($policy->reschedule_notice_hours)->isPast()) {
                        throw ValidationException::withMessages(['appointment_id' => ['The rescheduling window has passed.']]);
                    }
                    $this->assertWithinBookingWindow($request->requested_at, $policy, Tenant::query()->findOrFail($tenantId));
                    $workflow->update($appointment, ['appointment_date_time' => $request->requested_at->toIso8601String()], $actor);
                }
                $request->status = 'approved';
            } else {
                $request->status = 'declined';
            }
            $request->reviewed_by_user_id = $actor->id;
            $request->reviewed_at = now('UTC');
            $request->save();
            app(AuditLogService::class)->record('reviewed', 'patient_appointment_requests', $request->id, $actor->id);

            return $request->refresh();
        }, 3);
    }

    private function resolve(PatientPrincipal $principal, int $tenantId, string $patientRef, bool $lock = false): array
    {
        $link = PatientPrincipalLink::query()->where('patient_principal_id', $principal->id)->where('tenant_id', $tenantId)
            ->where('public_id', $patientRef)->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('authority_expires_at')->orWhere('authority_expires_at', '>', now('UTC')))
            ->where(fn ($q) => $q->where('relationship_type', 'self')->orWhere(fn ($guardian) => $guardian->where('relationship_type', 'guardian')
                ->whereNotNull('authority_verified_at')->whereNotNull('authority_type')))
            ->when($lock, fn ($q) => $q->lockForUpdate())->firstOrFail();
        $patient = Patient::query()->active()->where('tenant_id', $tenantId)->whereKey($link->patient_id)->firstOrFail();

        return [$link, $patient];
    }

    private function assertWithinBookingWindow(CarbonImmutable $requestedAt, PatientAppointmentPolicy $policy, Tenant $tenant): void
    {
        $now = CarbonImmutable::now($tenant->timezone ?: config('app.timezone'));
        $localRequestedAt = $requestedAt->setTimezone($tenant->timezone ?: config('app.timezone'));
        if ($localRequestedAt->lt($now->addHours($policy->minimum_notice_hours))
            || $localRequestedAt->gt($now->addDays($policy->maximum_days_ahead))) {
            throw ValidationException::withMessages(['requested_at' => ['The requested time is outside the clinic booking window.']]);
        }
    }

    private function appointmentSummary(Appointment $appointment): array
    {
        return [
            'appointment_id' => $appointment->id,
            'starts_at' => $appointment->appointment_date_time->toISOString(),
            'ends_at' => $appointment->appointment_date_time->copy()->addMinutes($appointment->duration_minutes)->toISOString(),
            'duration_minutes' => $appointment->duration_minutes,
            'status' => $appointment->status,
            'practitioner' => $appointment->dentist ? ['name' => trim($appointment->dentist->first_name.' '.$appointment->dentist->last_name)] : null,
            'service' => $appointment->treatment?->name,
        ];
    }

    private function policyData(?PatientAppointmentPolicy $policy): array
    {
        return [
            'self_service_enabled' => $policy?->self_service_enabled ?? false,
            'booking_mode' => 'request_only',
            'minimum_notice_hours' => $policy?->minimum_notice_hours ?? 24,
            'maximum_days_ahead' => $policy?->maximum_days_ahead ?? 90,
            'cancellation_notice_hours' => $policy?->cancellation_notice_hours ?? 24,
            'reschedule_notice_hours' => $policy?->reschedule_notice_hours ?? 24,
        ];
    }

    private function assertOnlyFields(array $input, array $allowed): void
    {
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['request' => ['Unsupported appointment request fields were supplied.']]);
        }
    }
}
