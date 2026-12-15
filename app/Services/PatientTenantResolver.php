<?php

namespace App\Services;

use App\Models\PatientPrincipal;
use App\Models\Tenant;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PatientTenantResolver
{
    public function resolve(PatientPrincipal $principal, ?string $requestedId = null): Tenant
    {
        $ids = DB::table('patient_principal_links')
            ->join('tenants', 'tenants.id', '=', 'patient_principal_links.tenant_id')
            ->join('patient', function ($join): void {
                $join->on('patient.id', '=', 'patient_principal_links.patient_id')
                    ->on('patient.tenant_id', '=', 'patient_principal_links.tenant_id');
            })
            ->where('patient_principal_links.patient_principal_id', $principal->id)
            ->where('patient_principal_links.status', 'active')
            ->where('tenants.active', true)
            ->whereNull('patient.archived_at')
            ->where(function ($query): void {
                $query->whereNull('patient_principal_links.authority_expires_at')
                    ->orWhere('patient_principal_links.authority_expires_at', '>', now('UTC'));
            })
            ->distinct()->orderBy('tenants.id')->limit(3)->pluck('tenants.id');

        if ($ids->isEmpty()) {
            throw new AuthorizationException('An active patient clinic relationship is required.');
        }

        if ($requestedId !== null) {
            if (! preg_match('/\A[1-9][0-9]{0,18}\z/', $requestedId)) {
                throw ValidationException::withMessages(['X-Tenant-Id' => ['A valid authorized clinic must be selected.']]);
            }

            if (! $ids->contains((int) $requestedId)) {
                throw new AuthorizationException('An active patient clinic relationship is required.');
            }

            return Tenant::whereKey((int) $requestedId)->where('active', true)->firstOrFail();
        }

        if ($ids->count() > 1) {
            throw ValidationException::withMessages(['X-Tenant-Id' => ['Select one of your active clinics.']]);
        }

        return Tenant::whereKey($ids->first())->where('active', true)->firstOrFail();
    }
}
