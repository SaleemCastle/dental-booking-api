<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PatientApiToken;
use App\Models\PatientPrincipal;
use App\Services\PatientApiTokenService;
use App\Services\PatientAuthAuditService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PatientSessionController extends Controller
{
    public function index(Request $request)
    {
        /** @var PatientPrincipal $principal */
        $principal = $request->user('patient');
        $sessions = PatientApiToken::where('patient_principal_id', $principal->id)
            ->whereNull('revoked_at')->where('expires_at', '>', now('UTC'))
            ->orderByDesc('created_at')->get(['public_id', 'name', 'created_at', 'last_used_at', 'expires_at']);

        return ApiResponse::success(['sessions' => $sessions], 'Patient sessions retrieved.', request: $request)
            ->header('Cache-Control', 'private, no-store');
    }

    public function rotate(Request $request, PatientApiTokenService $tokens, PatientAuthAuditService $audit)
    {
        /** @var PatientPrincipal $principal */
        $principal = $request->user('patient');
        $current = $request->attributes->get('patient_api_token');
        abort_unless($current instanceof PatientApiToken, 401);
        $session = $tokens->rotate($current, $principal);
        $audit->record('session.rotate', 'success', $principal->id, metadata: ['session_id' => $session['token']->public_id], request: $request);

        return ApiResponse::success([
            'token_type' => 'Bearer',
            'access_token' => $session['plain_text_token'],
            'expires_at' => $session['token']->expires_at->toISOString(),
            'session_id' => $session['token']->public_id,
        ], 'Patient session rotated.', request: $request)->header('Cache-Control', 'private, no-store');
    }

    public function destroyCurrent(Request $request, PatientApiTokenService $tokens, PatientAuthAuditService $audit)
    {
        /** @var PatientPrincipal $principal */
        $principal = $request->user('patient');
        $current = $request->attributes->get('patient_api_token');
        abort_unless($current instanceof PatientApiToken, 401);
        $tokens->revoke($current, $principal);
        $audit->record('session.logout', 'success', $principal->id, metadata: ['session_id' => $current->public_id], request: $request);

        return ApiResponse::success(message: 'Patient session revoked.', request: $request)->header('Cache-Control', 'private, no-store');
    }

    public function destroy(Request $request, string $session, PatientApiTokenService $tokens, PatientAuthAuditService $audit)
    {
        /** @var PatientPrincipal $principal */
        $principal = $request->user('patient');
        $token = PatientApiToken::where('public_id', $session)->where('patient_principal_id', $principal->id)->firstOrFail();
        $tokens->revoke($token, $principal);
        $audit->record('session.device_logout', 'success', $principal->id, metadata: ['session_id' => $token->public_id], request: $request);

        return ApiResponse::success(message: 'Patient session revoked.', request: $request)->header('Cache-Control', 'private, no-store');
    }
}
