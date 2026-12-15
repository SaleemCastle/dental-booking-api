<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\PatientAppointmentService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

final class PatientAppointmentController extends Controller
{
    public function __construct(private readonly PatientAppointmentService $service) {}

    public function index(Request $request, string $patientRef)
    {
        $page = $this->service->appointments($request->user('patient'), $this->tenantId($request), $patientRef, $request->query());

        return ApiResponse::success(['appointments' => $page->items()], 'Patient appointments retrieved.',
            meta: ['pagination' => $this->pagination($page)], request: $request)->header('Cache-Control', 'private, no-store');
    }

    public function show(Request $request, string $patientRef, int $appointment)
    {
        return ApiResponse::success(['appointment' => $this->service->appointment(
            $request->user('patient'), $this->tenantId($request), $patientRef, $appointment,
        )], 'Patient appointment retrieved.', request: $request)->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, string $patientRef)
    {
        $created = $this->service->request($request->user('patient'), $this->tenantId($request), $patientRef, $request->all());

        return ApiResponse::success(['request' => [
            'request_ref' => $created->public_id, 'kind' => $created->kind, 'status' => $created->status,
            'requested_at' => $created->requested_at?->toISOString(),
        ]], 'Appointment request submitted for clinic review.', statusCode: 202, request: $request)->header('Cache-Control', 'private, no-store');
    }

    public function requests(Request $request, string $patientRef)
    {
        $page = $this->service->patientRequests($request->user('patient'), $this->tenantId($request), $patientRef, $request->query());

        return ApiResponse::success(['requests' => $page->items()], 'Patient appointment requests retrieved.',
            meta: ['pagination' => $this->pagination($page)], request: $request)->header('Cache-Control', 'private, no-store');
    }

    public function practitioners(Request $request, string $patientRef)
    {
        return ApiResponse::success(['practitioners' => $this->service->practitioners(
            $request->user('patient'), $this->tenantId($request), $patientRef,
        )], 'Clinic practitioners retrieved.', request: $request)->header('Cache-Control', 'private, no-store');
    }

    private function tenantId(Request $request): int
    {
        return (int) $request->attributes->get('patient_tenant_id');
    }

    private function pagination(\Illuminate\Contracts\Pagination\LengthAwarePaginator $page): array
    {
        return [
            'currentPage' => $page->currentPage(), 'perPage' => $page->perPage(), 'total' => $page->total(),
            'lastPage' => $page->lastPage(), 'from' => $page->firstItem(), 'to' => $page->lastItem(), 'hasMorePages' => $page->hasMorePages(),
        ];
    }
}
