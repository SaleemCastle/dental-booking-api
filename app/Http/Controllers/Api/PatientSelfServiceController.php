<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PatientPrincipal;
use App\Services\PatientSelfService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

final class PatientSelfServiceController extends Controller
{
    public function __construct(private readonly PatientSelfService $service) {}

    public function profile(Request $request, string $patientRef)
    {
        return $this->response(['patient' => $this->service->profile($this->principal($request), $this->tenantId($request), $patientRef)], 'Patient profile retrieved.');
    }

    public function updateProfile(Request $request, string $patientRef)
    {
        return $this->response(['patient' => $this->service->updateProfile($this->principal($request), $this->tenantId($request), $patientRef, $request->all())], 'Patient profile updated.');
    }

    public function insurance(Request $request, string $patientRef)
    {
        $page = $this->service->insurance($this->principal($request), $this->tenantId($request), $patientRef, $request->query());

        return ApiResponse::success(['insurance' => $page->items()], 'Patient insurance summaries retrieved.',
            meta: ['pagination' => $this->pagination($page)], request: $request)->header('Cache-Control', 'private, no-store');
    }

    public function consents(Request $request, string $patientRef)
    {
        $page = $this->service->consents($this->principal($request), $this->tenantId($request), $patientRef, $request->query());

        return ApiResponse::success(['consents' => $page->items()], 'Patient consent history retrieved.',
            meta: ['pagination' => $this->pagination($page)], request: $request)->header('Cache-Control', 'private, no-store');
    }

    public function recordConsent(Request $request, string $patientRef)
    {
        $consent = $this->service->recordConsent($this->principal($request), $this->tenantId($request), $patientRef, $request->all());

        return $this->response(['consent' => [
            'purpose' => $consent->purpose, 'scope' => $consent->scope, 'channel' => $consent->channel,
            'status' => $consent->status, 'version' => $consent->version, 'text_version' => $consent->text_version,
            'captured_at' => $consent->captured_at?->toISOString(),
        ]], 'Patient consent recorded.', 201);
    }

    public function requestContactVerification(Request $request, string $patientRef)
    {
        $contact = $this->service->requestContactVerification($this->principal($request), $this->tenantId($request), $patientRef, $request->all());

        return $this->response(['contact' => [
            'id' => $contact->id, 'channel' => $contact->channel, 'status' => 'pending_verification',
        ]], 'Contact submitted for clinic verification.', 202);
    }

    private function principal(Request $request): PatientPrincipal
    {
        return $request->user('patient');
    }

    private function tenantId(Request $request): int
    {
        return (int) $request->attributes->get('patient_tenant_id');
    }

    private function pagination(\Illuminate\Contracts\Pagination\LengthAwarePaginator $page): array
    {
        return [
            'currentPage' => $page->currentPage(), 'perPage' => $page->perPage(),
            'total' => $page->total(), 'lastPage' => $page->lastPage(),
            'from' => $page->firstItem(), 'to' => $page->lastItem(), 'hasMorePages' => $page->hasMorePages(),
        ];
    }

    private function response(mixed $data, string $message, int $status = 200)
    {
        return ApiResponse::success($data, $message, statusCode: $status, request: request())
            ->header('Cache-Control', 'private, no-store');
    }
}
