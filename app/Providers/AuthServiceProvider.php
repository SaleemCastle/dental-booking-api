<?php

namespace App\Providers;

use App\Models\Appointment;
use App\Models\AuditLog;
use App\Models\ClinicalNote;
use App\Models\Concerns\BelongsToTenant;
use App\Models\DentalChartRevision;
use App\Models\InsurancePlan;
use App\Models\InsurancePlanVersion;
use App\Models\Insurer;
use App\Models\Invoice;
use App\Models\Patient;
use App\Models\PatientDocument;
use App\Models\Payment;
use App\Models\PaymentLink;
use App\Models\ProviderAvailability;
use App\Models\Task;
use App\Models\Treatment;
use App\Models\TreatmentPlan;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use App\Policies\AuditLogPolicy;
use App\Policies\ClinicalNotePolicy;
use App\Policies\DentalChartRevisionPolicy;
use App\Policies\InsurancePlanPolicy;
use App\Policies\InsurancePlanVersionPolicy;
use App\Policies\InsurerPolicy;
use App\Policies\InvoicePolicy;
use App\Policies\PatientDocumentPolicy;
use App\Policies\PatientPolicy;
use App\Policies\PaymentLinkPolicy;
use App\Policies\PaymentPolicy;
use App\Policies\ProviderAvailabilityPolicy;
use App\Policies\TaskPolicy;
use App\Policies\TreatmentPlanPolicy;
use App\Policies\TreatmentPolicy;
use App\Tenancy\TenantContext;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Support\Providers\AuthServiceProvider as ServiceProvider;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class AuthServiceProvider extends ServiceProvider
{
    /**
     * The policy mappings for the application.
     *
     * @var array<class-string, class-string>
     */
    protected $policies = [
        Appointment::class => AppointmentPolicy::class,
        AuditLog::class => AuditLogPolicy::class,
        ClinicalNote::class => ClinicalNotePolicy::class,
        DentalChartRevision::class => DentalChartRevisionPolicy::class,
        Patient::class => PatientPolicy::class,
        PatientDocument::class => PatientDocumentPolicy::class,
        Invoice::class => InvoicePolicy::class,
        Insurer::class => InsurerPolicy::class,
        InsurancePlan::class => InsurancePlanPolicy::class,
        InsurancePlanVersion::class => InsurancePlanVersionPolicy::class,
        Payment::class => PaymentPolicy::class,
        PaymentLink::class => PaymentLinkPolicy::class,
        ProviderAvailability::class => ProviderAvailabilityPolicy::class,
        Task::class => TaskPolicy::class,
        Treatment::class => TreatmentPolicy::class,
        TreatmentPlan::class => TreatmentPlanPolicy::class,
    ];

    /**
     * Register any authentication / authorization services.
     */
    public function boot(): void
    {
        $this->registerPolicies();

        Auth::extend('patient-token', function ($app, string $name, array $config): \Illuminate\Contracts\Auth\Guard {
            return new \App\Auth\PatientRequestGuard(
                fn ($request) => app(\App\Auth\PatientTokenAuthenticator::class)->authenticate($request),
                $app['request'],
                $app['auth']->createUserProvider($config['provider'] ?? null),
            );
        });

        Gate::before(function (User $user, string $ability, mixed $arguments = null) {
            $resource = is_array($arguments) ? ($arguments[0] ?? null) : $arguments;

            $tenantOwned = ($resource instanceof Model || (is_string($resource) && is_subclass_of($resource, Model::class)))
                && in_array(BelongsToTenant::class, class_uses_recursive($resource), true);

            if ($tenantOwned) {
                if (! $user->isMemberOfCurrentTenant()
                    || ($resource instanceof Model && $resource->exists && (int) $resource->tenant_id !== app(TenantContext::class)->id())) {
                    return false;
                }
            }

            if ($resource instanceof Insurer || $resource === Insurer::class
                || $resource instanceof InsurancePlan || $resource === InsurancePlan::class
                || $resource instanceof InsurancePlanVersion || $resource === InsurancePlanVersion::class
                || $resource instanceof ClinicalNote || $resource === ClinicalNote::class
                || $resource instanceof PatientDocument || $resource === PatientDocument::class
                || $resource instanceof DentalChartRevision || $resource === DentalChartRevision::class
                || $resource instanceof TreatmentPlan || $resource === TreatmentPlan::class
                || $resource instanceof Invoice || $resource === Invoice::class
                || $resource instanceof Payment || $resource === Payment::class
                || $resource instanceof PaymentLink || $resource === PaymentLink::class
                || $resource instanceof AuditLog || $resource === AuditLog::class) {
                return null;
            }

            return $user->canPerform($ability, $resource) ?: null;
        });

        ResetPassword::createUrlUsing(function (object $notifiable, string $token) {
            return config('app.frontend_url')."/password-reset/$token?email={$notifiable->getEmailForPasswordReset()}";
        });

        //
    }
}
