<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\AppointmentWorkflow;
use App\Services\PatientAppointmentService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

final class PatientAppointmentPolicyController extends Controller
{
    public function __construct(private readonly PatientAppointmentService $service) {}

    public function show(Request $request)
    {
        $this->authorizeStaff($request, ['appointments.view']);

        return ApiResponse::success(['policy' => $this->service->policy($this->tenantId($request))], 'Patient appointment policy retrieved.', request: $request);
    }

    public function update(Request $request)
    {
        $this->authorizeStaff($request, ['appointments.create']);

        return ApiResponse::success(['policy' => $this->service->updatePolicy(
            $this->tenantId($request), $request->all(), $request->user(),
        )], 'Patient appointment policy updated.', request: $request);
    }

    public function requests(Request $request)
    {
        $this->authorizeStaff($request, ['appointments.view', 'patients.view']);
        $page = $this->service->requests($this->tenantId($request), $request->query());
        $items = $page->getCollection()->map(fn ($item) => [
            'request_ref' => $item->public_id, 'kind' => $item->kind, 'status' => $item->status,
            'patient' => ['id' => $item->patient_id, 'name' => trim($item->patient->firstName.' '.$item->patient->lastName)],
            'appointment_id' => $item->appointment_id,
            'preferred_practitioner' => $item->dentist ? ['id' => $item->preferred_dentist_id, 'name' => trim($item->dentist->first_name.' '.$item->dentist->last_name)] : null,
            'requested_at' => $item->requested_at?->toISOString(), 'patient_note' => $item->patient_note,
            'created_at' => $item->created_at?->toISOString(), 'reviewed_at' => $item->reviewed_at?->toISOString(),
        ]);
        $page->setCollection($items);

        return ApiResponse::success(['requests' => $page->items()], 'Patient appointment requests retrieved.', meta: ['pagination' => [
            'currentPage' => $page->currentPage(), 'perPage' => $page->perPage(), 'total' => $page->total(),
            'lastPage' => $page->lastPage(), 'hasMorePages' => $page->hasMorePages(),
        ]], request: $request)->header('Cache-Control', 'private, no-store');
    }

    public function review(Request $request, string $requestRef, AppointmentWorkflow $workflow)
    {
        $this->authorizeStaff($request, ['appointments.create', 'patients.view']);
        $result = $this->service->review($this->tenantId($request), $requestRef, $request->all(), $request->user(), $workflow);

        return ApiResponse::success(['request' => [
            'request_ref' => $result->public_id, 'kind' => $result->kind, 'status' => $result->status,
            'appointment_id' => $result->appointment_id, 'reviewed_at' => $result->reviewed_at?->toISOString(),
        ]], 'Patient appointment request reviewed.', request: $request);
    }

    private function authorizeStaff(Request $request, array $permissions): void
    {
        if (! $request->user()->isMemberOfCurrentTenant()) {
            abort(403);
        }
        foreach ($permissions as $permission) {
            if (! $request->user()->hasPermission($permission)) {
                abort(403);
            }
        }
    }

    private function tenantId(Request $request): int
    {
        return (int) $request->attributes->get('tenant_id');
    }
}
