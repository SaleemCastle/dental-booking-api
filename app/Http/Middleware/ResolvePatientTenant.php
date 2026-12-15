<?php

namespace App\Http\Middleware;

use App\Models\PatientPrincipal;
use App\Services\PatientTenantResolver;
use App\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

final class ResolvePatientTenant
{
    public function __construct(
        private readonly PatientTenantResolver $resolver,
        private readonly TenantContext $context,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $principal = $request->user('patient');
        abort_unless($principal instanceof PatientPrincipal, 401);

        foreach (['tenant_id', 'tenantId', 'clinic_id', 'clinicId', 'patient_id', 'patientId', 'guardian_id', 'guardianId'] as $field) {
            if ($request->exists($field)) {
                throw ValidationException::withMessages([$field => ['Clinic and patient scope come from the authenticated patient relationship.']]);
            }
        }

        $tenant = $this->resolver->resolve($principal, $request->header('X-Tenant-Id'));

        return $this->context->run($tenant, function () use ($request, $next, $tenant): Response {
            $request->attributes->set('patient_tenant_id', $tenant->id);
            $response = $next($request);
            $response->headers->set('X-Tenant-Id', (string) $tenant->id);

            return $response;
        });
    }
}
