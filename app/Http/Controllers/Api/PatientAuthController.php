<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PatientPrincipal;
use App\Services\PatientApiTokenService;
use App\Services\PatientAuthAuditService;
use App\Services\PatientEnrollmentService;
use App\Services\PatientIdentityLookup;
use App\Services\PatientPasswordResetService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rules\Password;

final class PatientAuthController extends Controller
{
    public function createSession(Request $request, PatientIdentityLookup $lookup, PatientApiTokenService $tokens, PatientAuthAuditService $audit)
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:254'],
            'password' => ['required', 'string', 'max:200'],
            'device_name' => ['sometimes', 'nullable', 'string', 'max:80', 'regex:/\A[^\x00-\x1F\x7F]*\z/u'],
        ]);
        $identifierHash = $lookup->hash($data['email']);
        $principal = PatientPrincipal::where('email_lookup_hash', $identifierHash)->first();
        $hasClinic = $principal !== null && DB::table('patient_principal_links')
            ->join('tenants', 'tenants.id', '=', 'patient_principal_links.tenant_id')
            ->join('patient', function ($join): void {
                $join->on('patient.id', '=', 'patient_principal_links.patient_id')
                    ->on('patient.tenant_id', '=', 'patient_principal_links.tenant_id');
            })
            ->where('patient_principal_links.patient_principal_id', $principal->id)
            ->where('patient_principal_links.status', 'active')->where('tenants.active', true)
            ->whereNull('patient.archived_at')
            ->where(function ($query): void {
                $query->whereNull('patient_principal_links.authority_expires_at')
                    ->orWhere('patient_principal_links.authority_expires_at', '>', now('UTC'));
            })->exists();

        if ($principal === null || $principal->status !== 'active' || $principal->email_verified_at === null
            || ! Hash::check($data['password'], $principal->password) || ! $hasClinic) {
            $audit->record('session.login', 'denied', identifierHash: $identifierHash, request: $request);

            return ApiResponse::error('The provided credentials are invalid.', 401, 'unauthenticated', request: $request);
        }

        $principal->forceFill(['last_login_at' => now('UTC')])->save();
        $session = $tokens->issue($principal, $data['device_name'] ?? 'mobile');
        $audit->record('session.login', 'success', $principal->id, identifierHash: $identifierHash, request: $request, metadata: ['session_id' => $session['token']->public_id]);

        return ApiResponse::success([
            'token_type' => 'Bearer',
            'access_token' => $session['plain_text_token'],
            'expires_at' => $session['token']->expires_at->toISOString(),
            'session_id' => $session['token']->public_id,
            'principal' => ['id' => $principal->id, 'email' => $principal->email],
        ], 'Patient session created.', 201, request: $request)->header('Cache-Control', 'private, no-store');
    }

    public function claimEnrollment(Request $request, PatientEnrollmentService $enrollments)
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
            'password' => ['required', 'confirmed', Password::min(12)->letters()->numbers()],
            'device_name' => ['sometimes', 'nullable', 'string', 'max:80', 'regex:/\A[^\x00-\x1F\x7F]*\z/u'],
        ]);
        $result = $enrollments->claim($data['token'], $data['password'], $data['device_name'] ?? 'mobile', $request);
        if (! $result['ok']) {
            return ApiResponse::error('This enrollment link is invalid or expired.', 422, 'invalid_enrollment', request: $request);
        }

        return ApiResponse::success([
            'token_type' => 'Bearer',
            'access_token' => $result['session']['plain_text_token'],
            'expires_at' => $result['session']['token']->expires_at->toISOString(),
            'session_id' => $result['session']['token']->public_id,
            'principal' => ['id' => $result['principal']->id, 'email' => $result['principal']->email],
            'relationship' => $result['link']->relationship_type,
        ], 'Enrollment completed.', 201, request: $request)->header('Cache-Control', 'private, no-store');
    }

    public function requestPasswordReset(Request $request, PatientPasswordResetService $resets)
    {
        $data = $request->validate(['email' => ['required', 'email:rfc', 'max:254']]);
        $resets->request($data['email']);

        return ApiResponse::success(message: 'If the account is eligible, reset instructions will be sent.', statusCode: 202, request: $request)
            ->header('Cache-Control', 'private, no-store');
    }

    public function confirmPasswordReset(Request $request, PatientPasswordResetService $resets)
    {
        $data = $request->validate([
            'email' => ['required', 'email:rfc', 'max:254'],
            'token' => ['required', 'string', 'size:64', 'regex:/\A[a-f0-9]{64}\z/'],
            'password' => ['required', 'confirmed', Password::min(12)->letters()->numbers()],
        ]);
        if (! $resets->reset($data['email'], $data['token'], $data['password'])) {
            return ApiResponse::error('This password-reset link is invalid or expired.', 422, 'invalid_password_reset', request: $request);
        }

        return ApiResponse::success(message: 'Password reset completed. Sign in with your new password.', request: $request)
            ->header('Cache-Control', 'private, no-store');
    }
}
