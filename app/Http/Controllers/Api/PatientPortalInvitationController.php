<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Patient;
use App\Services\PatientEnrollmentService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

final class PatientPortalInvitationController extends Controller
{
    public function store(Request $request, Patient $patient, PatientEnrollmentService $enrollments)
    {
        $this->authorize('view', $patient);
        $challenge = $enrollments->invite($patient, $request->all(), $request->user());

        return ApiResponse::success([
            'invitation_id' => $challenge->id,
            'relationship_type' => $challenge->relationship_type,
            'expires_at' => $challenge->expires_at->toISOString(),
        ], 'If eligible, an enrollment invitation will be delivered.', 202, request: $request)
            ->header('Cache-Control', 'private, no-store');
    }

    public function revoke(Request $request, Patient $patient, string $link, PatientEnrollmentService $enrollments)
    {
        $this->authorize('view', $patient);
        $revoked = $enrollments->revoke($patient, $link, $request->user());

        return ApiResponse::success([
            'link_id' => $revoked->public_id,
            'status' => $revoked->status,
            'revoked_at' => $revoked->revoked_at?->toISOString(),
        ], 'Patient portal relationship revoked.', request: $request);
    }
}
