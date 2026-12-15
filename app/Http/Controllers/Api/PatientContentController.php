<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PatientPrincipal;
use App\Services\PatientMobileContentService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;

final class PatientContentController extends Controller
{
    public function __construct(private readonly PatientMobileContentService $service) {}

    public function treatmentPlans(Request $request, string $patientRef)
    {
        return $this->response(['treatment_plans' => $this->service->treatmentPlans($this->principal($request), $this->tenantId($request), $patientRef)], 'Approved treatment plans retrieved.');
    }

    public function intakeForm(Request $request, string $patientRef)
    {
        return $this->response(['form' => $this->service->intakeForm($this->principal($request), $this->tenantId($request), $patientRef)], 'Patient intake form retrieved.');
    }

    public function intakeHistory(Request $request, string $patientRef)
    {
        $page = $this->service->intakeHistory($this->principal($request), $this->tenantId($request), $patientRef, $request->query());

        return $this->paged($request, $page->items(), 'intake_submissions', $page, 'Patient intake history retrieved.');
    }

    public function submitIntake(Request $request, string $patientRef)
    {
        $submission = $this->service->submitIntake($this->principal($request), $this->tenantId($request), $patientRef, $request->all());

        return $this->response(['submission' => $submission], 'Patient intake submitted.', 201);
    }

    public function documents(Request $request, string $patientRef)
    {
        return $this->response(['documents' => $this->service->documents($this->principal($request), $this->tenantId($request), $patientRef)], 'Shared patient documents retrieved.');
    }

    public function downloadLink(Request $request, string $patientRef, string $grantRef)
    {
        $grant = $this->service->documentGrant($this->principal($request), $this->tenantId($request), $patientRef, $grantRef);
        $expiresAt = min($grant->expires_at->getTimestamp(), now('UTC')->addMinutes(5)->getTimestamp());
        $url = URL::temporarySignedRoute('patient.v1.documents.download', now('UTC')->setTimestamp($expiresAt), [
            'patientRef' => $patientRef, 'grantRef' => $grantRef,
        ]);

        return $this->response(['download' => ['url' => $url, 'expires_at' => now('UTC')->setTimestamp($expiresAt)->toISOString()]], 'Short-lived document download link issued.');
    }

    public function download(Request $request, string $patientRef, string $grantRef)
    {
        [$document, $stream] = $this->service->downloadDocument($this->principal($request), $this->tenantId($request), $patientRef, $grantRef);

        return response()->streamDownload(function () use ($stream): void {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
            }
        }, $document->original_filename, [
            'Content-Type' => $document->mime_type, 'Content-Length' => (string) $document->size_bytes,
            'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    private function principal(Request $request): PatientPrincipal
    {
        return $request->user('patient');
    }

    private function tenantId(Request $request): int
    {
        return (int) $request->attributes->get('patient_tenant_id');
    }

    private function response(mixed $data, string $message, int $status = 200)
    {
        return ApiResponse::success($data, $message, statusCode: $status, request: request())
            ->header('Cache-Control', 'private, no-store');
    }

    private function paged(Request $request, array $items, string $key, $page, string $message)
    {
        return ApiResponse::success([$key => $items], $message, meta: ['pagination' => [
            'currentPage' => $page->currentPage(), 'perPage' => $page->perPage(), 'total' => $page->total(),
            'lastPage' => $page->lastPage(), 'from' => $page->firstItem(), 'to' => $page->lastItem(), 'hasMorePages' => $page->hasMorePages(),
        ]], request: $request)->header('Cache-Control', 'private, no-store');
    }
}
