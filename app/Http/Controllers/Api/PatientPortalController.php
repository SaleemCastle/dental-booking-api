<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PatientPrincipal;
use App\Support\ApiResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class PatientPortalController extends Controller
{
    public function me(Request $request)
    {
        /** @var PatientPrincipal $principal */
        $principal = $request->user('patient');

        return ApiResponse::success(['principal' => [
            'id' => $principal->id,
            'email' => $principal->email,
            'email_verified_at' => $principal->email_verified_at?->toISOString(),
        ]], 'Patient identity retrieved.', request: $request)->header('Cache-Control', 'private, no-store');
    }

    public function clinics(Request $request)
    {
        /** @var PatientPrincipal $principal */
        $principal = $request->user('patient');
        $clinics = DB::table('patient_principal_links')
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
            })
            ->select(['tenants.id', 'tenants.name'])->distinct()->orderBy('tenants.name')->get();

        return ApiResponse::success(['clinics' => $clinics], 'Authorized clinics retrieved.', request: $request)
            ->header('Cache-Control', 'private, no-store');
    }

    public function patients(Request $request)
    {
        /** @var PatientPrincipal $principal */
        $principal = $request->user('patient');
        $tenantId = (int) $request->attributes->get('patient_tenant_id');
        $links = DB::table('patient_principal_links')
            ->join('patient', function ($join): void {
                $join->on('patient.id', '=', 'patient_principal_links.patient_id')
                    ->on('patient.tenant_id', '=', 'patient_principal_links.tenant_id');
            })
            ->where('patient_principal_links.patient_principal_id', $principal->id)
            ->where('patient_principal_links.tenant_id', $tenantId)
            ->where('patient_principal_links.status', 'active')
            ->whereNull('patient.archived_at')
            ->where(function ($query): void {
                $query->whereNull('patient_principal_links.authority_expires_at')
                    ->orWhere('patient_principal_links.authority_expires_at', '>', now('UTC'));
            })
            ->orderBy('patient_principal_links.id')
            ->get([
                'patient_principal_links.public_id as patient_ref',
                'patient_principal_links.relationship_type',
                'patient.firstName as first_name',
                'patient.lastName as last_name',
            ]);

        return ApiResponse::success(['patients' => $links], 'Authorized patient relationships retrieved.', request: $request)
            ->header('Cache-Control', 'private, no-store');
    }
}
