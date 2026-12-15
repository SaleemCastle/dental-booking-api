<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PatientPrincipal;
use App\Services\PatientMessagingService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;

final class PatientConversationController extends Controller
{
    public function __construct(private readonly PatientMessagingService $service) {}

    public function index(Request $request, string $patientRef)
    {
        $page = $this->service->threads($this->principal($request), $this->tenantId($request), $patientRef, $request->query());

        return $this->paged($request, $page, 'threads', 'Patient conversations retrieved.');
    }

    public function show(Request $request, string $patientRef, int $thread)
    {
        return $this->response(['thread' => $this->service->thread(
            $this->principal($request), $this->tenantId($request), $patientRef, $thread,
        )], 'Patient conversation retrieved.');
    }

    public function messages(Request $request, string $patientRef, int $thread)
    {
        $page = $this->service->messages($this->principal($request), $this->tenantId($request), $patientRef, $thread, $request->query());

        return $this->paged($request, $page, 'messages', 'Patient conversation messages retrieved.');
    }

    public function send(Request $request, string $patientRef, int $thread)
    {
        $result = $this->service->send($this->principal($request), $this->tenantId($request), $patientRef, $thread, $request->all());

        return $this->response(['message' => $result['message']], $result['created'] ? 'Patient message sent.' : 'Patient message already recorded.', $result['created'] ? 201 : 200);
    }

    public function registerDevice(Request $request, string $patientRef)
    {
        return $this->response(['device' => $this->service->registerDevice(
            $this->principal($request), $this->tenantId($request), $patientRef, $request->all(),
        )], 'Patient device registered; push delivery availability is reported separately.', 201);
    }

    public function revokeDevice(Request $request, string $patientRef, string $deviceRef)
    {
        $this->service->revokeDevice($this->principal($request), $this->tenantId($request), $patientRef, $deviceRef);

        return $this->response(['device_ref' => $deviceRef, 'push_status' => 'revoked', 'delivery_enabled' => false], 'Patient device subscription revoked.');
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
            'lastPage' => $page->lastPage(), 'from' => $page->firstItem(), 'to' => $page->lastItem(),
            'hasMorePages' => $page->hasMorePages(),
        ]], request: $request)->header('Cache-Control', 'private, no-store');
    }

    private function response(mixed $data, string $message, int $status = 200)
    {
        return ApiResponse::success($data, $message, statusCode: $status, request: request())
            ->header('Cache-Control', 'private, no-store');
    }
}
