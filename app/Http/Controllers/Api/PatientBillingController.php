<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PatientPrincipal;
use App\Services\PatientSelfService;
use App\Services\PaymentLinkWorkflow;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class PatientBillingController extends Controller
{
    public function __construct(private readonly PatientSelfService $service, private readonly PaymentLinkWorkflow $payments) {}

    public function invoices(Request $request, string $patientRef)
    {
        $page = $this->service->invoices($this->principal($request), $this->tenantId($request), $patientRef, $request->query());

        return $this->paged($request, $page, 'invoices', 'Patient invoices retrieved.');
    }

    public function receipts(Request $request, string $patientRef)
    {
        $page = $this->service->receipts($this->principal($request), $this->tenantId($request), $patientRef, $request->query());

        return $this->paged($request, $page, 'receipts', 'Patient receipts retrieved.');
    }

    public function checkout(Request $request, string $patientRef, int $invoice)
    {
        $data = $this->service->createCheckout($this->principal($request), $this->tenantId($request), $patientRef, $invoice, $request->all(), $this->payments);

        return ApiResponse::success(['checkout' => $data], 'Hosted checkout prepared.', request: $request)
            ->header('Cache-Control', 'private, no-store');
    }

    private function principal(Request $request): PatientPrincipal
    {
        return $request->user('patient');
    }

    private function tenantId(Request $request): int
    {
        return (int) $request->attributes->get('patient_tenant_id');
    }

    private function paged(Request $request, LengthAwarePaginator $page, string $key, string $message)
    {
        return ApiResponse::success([$key => $page->items()], $message, meta: ['pagination' => [
            'currentPage' => $page->currentPage(), 'perPage' => $page->perPage(), 'total' => $page->total(),
            'lastPage' => $page->lastPage(), 'from' => $page->firstItem(), 'to' => $page->lastItem(), 'hasMorePages' => $page->hasMorePages(),
        ]], request: $request)->header('Cache-Control', 'private, no-store');
    }
}
