<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class PatientAuthAuditService
{
    public function record(
        string $action,
        string $outcome,
        ?int $principalId = null,
        ?int $tenantId = null,
        ?string $identifierHash = null,
        ?Request $request = null,
        array $metadata = [],
    ): void {
        $request ??= request();
        $requestId = $request->attributes->get('request_id');
        $userAgent = $request->userAgent();
        $safeMetadata = collect($metadata)->only(['session_id', 'link_id', 'reason'])->all();

        DB::table('patient_auth_events')->insert([
            'patient_principal_id' => $principalId,
            'tenant_id' => $tenantId,
            'action' => $action,
            'outcome' => $outcome,
            'identifier_hash' => $identifierHash,
            'request_id' => is_string($requestId) && preg_match('/\A[A-Za-z0-9._:-]{1,100}\z/', $requestId) ? $requestId : null,
            'ip_address' => filter_var($request->ip(), FILTER_VALIDATE_IP) ? $request->ip() : null,
            'user_agent' => $userAgent === null ? null : Str::substr(preg_replace('/[\x00-\x1F\x7F]/u', '', $userAgent) ?? '', 0, 512),
            'occurred_at' => now('UTC'),
            'metadata' => $safeMetadata === [] ? null : json_encode($safeMetadata, JSON_THROW_ON_ERROR),
        ]);
    }
}
