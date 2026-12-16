<?php

use App\Http\Controllers\Api\AppointmentController;
use App\Http\Controllers\Api\AppointmentLocationController;
use App\Http\Controllers\Api\AuditLogController;
use App\Http\Controllers\Api\ClinicalNoteController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DentalChartController;
use App\Http\Controllers\Api\DentistController;
use App\Http\Controllers\Api\EquipmentController;
use App\Http\Controllers\Api\InventoryController;
use App\Http\Controllers\Api\InventoryReportController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\PatientController;
use App\Http\Controllers\Api\PatientDocumentController;
use App\Http\Controllers\Api\PaymentController;
use App\Http\Controllers\Api\PaymentLinkController;
use App\Http\Controllers\Api\ProcurementController;
use App\Http\Controllers\Api\ProviderAvailabilityController;
use App\Http\Controllers\Api\ReferralController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\SupplierInvoiceController;
use App\Http\Controllers\Api\SupplierReceiptController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\TokenController;
use App\Http\Controllers\Api\TreatmentController;
use App\Http\Controllers\Api\TreatmentPlanController;
use App\Http\Controllers\Api\UserController;
use App\Http\Middleware\RequireAdminRole;
use App\Support\ApiResponse;
use App\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| is assigned the "api" middleware group. Enjoy building your API!
|
*/

Route::get('health', function (Request $request) {
    return ApiResponse::success([
        'status' => 'ok',
        'service' => config('app.name'),
        'timestamp' => now()->toISOString(),
    ], 'Service is healthy.', request: $request);
});

Route::post('auth/token', [TokenController::class, 'store']);

Route::prefix('patient/v1')->group(function (): void {
    Route::middleware('throttle:patient-auth')->group(function (): void {
        Route::post('auth/enrollment/claim', [\App\Http\Controllers\Api\PatientAuthController::class, 'claimEnrollment']);
        Route::post('auth/sessions', [\App\Http\Controllers\Api\PatientAuthController::class, 'createSession']);
        Route::post('auth/password-reset', [\App\Http\Controllers\Api\PatientAuthController::class, 'requestPasswordReset']);
        Route::post('auth/password-reset/confirm', [\App\Http\Controllers\Api\PatientAuthController::class, 'confirmPasswordReset']);
    });

    Route::middleware('auth:patient')->group(function (): void {
        Route::get('me', [\App\Http\Controllers\Api\PatientPortalController::class, 'me']);
        Route::get('clinics', [\App\Http\Controllers\Api\PatientPortalController::class, 'clinics']);
        Route::get('auth/sessions', [\App\Http\Controllers\Api\PatientSessionController::class, 'index']);
        Route::post('auth/sessions/rotate', [\App\Http\Controllers\Api\PatientSessionController::class, 'rotate']);
        Route::delete('auth/sessions/current', [\App\Http\Controllers\Api\PatientSessionController::class, 'destroyCurrent']);
        Route::delete('auth/sessions/{session}', [\App\Http\Controllers\Api\PatientSessionController::class, 'destroy'])->whereUuid('session');

        Route::middleware('patient.tenant')->group(function (): void {
            Route::get('patients', [\App\Http\Controllers\Api\PatientPortalController::class, 'patients']);
            Route::prefix('patients/{patientRef}')->controller(\App\Http\Controllers\Api\PatientSelfServiceController::class)->group(function (): void {
                Route::get('profile', 'profile')->whereUuid('patientRef');
                Route::patch('profile', 'updateProfile')->whereUuid('patientRef');
                Route::get('insurance', 'insurance')->whereUuid('patientRef');
                Route::get('consents', 'consents')->whereUuid('patientRef');
                Route::post('consents', 'recordConsent')->whereUuid('patientRef');
                Route::post('contact-verification-requests', 'requestContactVerification')->whereUuid('patientRef');
                Route::get('treatment-plans', [\App\Http\Controllers\Api\PatientContentController::class, 'treatmentPlans'])->whereUuid('patientRef');
                Route::get('intake/form', [\App\Http\Controllers\Api\PatientContentController::class, 'intakeForm'])->whereUuid('patientRef');
                Route::get('intake/submissions', [\App\Http\Controllers\Api\PatientContentController::class, 'intakeHistory'])->whereUuid('patientRef');
                Route::post('intake/submissions', [\App\Http\Controllers\Api\PatientContentController::class, 'submitIntake'])->whereUuid('patientRef')->middleware('throttle:10,1');
                Route::get('documents', [\App\Http\Controllers\Api\PatientContentController::class, 'documents'])->whereUuid('patientRef');
                Route::post('documents/{grantRef}/download-link', [\App\Http\Controllers\Api\PatientContentController::class, 'downloadLink'])->whereUuid('patientRef')->whereUuid('grantRef')->middleware('throttle:10,1');
                Route::get('documents/{grantRef}/download', [\App\Http\Controllers\Api\PatientContentController::class, 'download'])->whereUuid('patientRef')->whereUuid('grantRef')->middleware('signed')->name('patient.v1.documents.download');
                Route::get('invoices', [\App\Http\Controllers\Api\PatientBillingController::class, 'invoices'])->whereUuid('patientRef');
                Route::get('receipts', [\App\Http\Controllers\Api\PatientBillingController::class, 'receipts'])->whereUuid('patientRef');
                Route::post('invoices/{invoice}/checkout', [\App\Http\Controllers\Api\PatientBillingController::class, 'checkout'])->whereUuid('patientRef')->whereNumber('invoice')->middleware('throttle:10,1');
                Route::get('appointments', [\App\Http\Controllers\Api\PatientAppointmentController::class, 'index'])->whereUuid('patientRef');
                Route::get('appointments/{appointment}', [\App\Http\Controllers\Api\PatientAppointmentController::class, 'show'])->whereUuid('patientRef')->whereNumber('appointment');
                Route::get('practitioners', [\App\Http\Controllers\Api\PatientAppointmentController::class, 'practitioners'])->whereUuid('patientRef');
                Route::post('appointment-requests', [\App\Http\Controllers\Api\PatientAppointmentController::class, 'store'])->whereUuid('patientRef')->middleware('throttle:20,1');
                Route::get('appointment-requests', [\App\Http\Controllers\Api\PatientAppointmentController::class, 'requests'])->whereUuid('patientRef');
                Route::get('conversations', [\App\Http\Controllers\Api\PatientConversationController::class, 'index'])->whereUuid('patientRef');
                Route::get('conversations/{thread}', [\App\Http\Controllers\Api\PatientConversationController::class, 'show'])->whereUuid('patientRef')->whereNumber('thread');
                Route::get('conversations/{thread}/messages', [\App\Http\Controllers\Api\PatientConversationController::class, 'messages'])->whereUuid('patientRef')->whereNumber('thread');
                Route::post('conversations/{thread}/messages', [\App\Http\Controllers\Api\PatientConversationController::class, 'send'])->whereUuid('patientRef')->whereNumber('thread')->middleware('throttle:30,1');
                Route::post('devices', [\App\Http\Controllers\Api\PatientConversationController::class, 'registerDevice'])->whereUuid('patientRef')->middleware('throttle:10,1');
                Route::delete('devices/{deviceRef}', [\App\Http\Controllers\Api\PatientConversationController::class, 'revokeDevice'])->whereUuid('patientRef')->whereUuid('deviceRef');
            });
        });
    });
});

Route::prefix('platform')->middleware(['auth:sanctum', \App\Http\Middleware\RequirePlatformOperator::class])->group(function () {
    Route::get('tenants', [\App\Http\Controllers\Api\PlatformTenantController::class, 'index']);
    Route::post('tenants', [\App\Http\Controllers\Api\PlatformTenantController::class, 'store']);
    Route::get('tenants/{tenant}', [\App\Http\Controllers\Api\PlatformTenantController::class, 'show'])->whereNumber('tenant');
    Route::patch('tenants/{tenant}/status', [\App\Http\Controllers\Api\PlatformTenantController::class, 'status'])->whereNumber('tenant');
});

Route::middleware('auth:sanctum')->get('tenants', function (Request $request) {
    return ApiResponse::success(['tenants' => $request->user()->tenants()->where('active', true)->orderBy('tenants.id')->get()], 'Clinic memberships retrieved.');
});

Route::middleware('auth:sanctum')->delete('auth/token', [TokenController::class, 'destroy']);

Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
    Route::post('patients/{patient}/portal-invitations', [\App\Http\Controllers\Api\PatientPortalInvitationController::class, 'store'])->whereNumber('patient');
    Route::post('patients/{patient}/portal-links/{link}/revoke', [\App\Http\Controllers\Api\PatientPortalInvitationController::class, 'revoke'])->whereNumber('patient')->whereUuid('link');
    Route::prefix('staff-notifications')->controller(\App\Http\Controllers\Api\StaffNotificationController::class)->group(function () {
        Route::get('/', 'index');
        Route::get('unread-count', 'unreadCount');
        Route::post('read-all', 'readAll');
        Route::post('{id}/read', 'read')->where('id', '[1-9][0-9]{0,18}');
    });
    Route::prefix('staff-notifications/preferences')->controller(\App\Http\Controllers\Api\StaffNotificationPreferenceController::class)->group(function () {
        Route::get('', 'index');
        Route::put('', 'update');
    });

    Route::prefix('inventory/reports')->controller(InventoryReportController::class)->group(function () {
        Route::get('low-stock', 'lowStock');
        Route::get('expiry', 'expiry');
    });

    Route::prefix('equipment')->controller(EquipmentController::class)->group(function () {
        Route::get('', 'index');
        Route::post('', 'store');
        Route::get('{equipment}', 'show')->whereNumber('equipment');
        Route::patch('{equipment}', 'update')->whereNumber('equipment');
        foreach (['maintenance' => 'maintenance', 'warranties' => 'warranty'] as $path => $kind) {
            Route::get("{equipment}/$path", 'history')->whereNumber('equipment')->defaults('kind', $kind);
            Route::post("{equipment}/$path", 'record')->whereNumber('equipment')->defaults('kind', $kind);
        }
    });

    Route::prefix('procurement/supplier-invoices')->controller(SupplierInvoiceController::class)->group(function () {
        Route::get('', 'index');
        Route::post('', 'store');
        Route::get('{supplier_invoice}', 'show')->whereNumber('supplier_invoice');
    });

    Route::prefix('procurement/supplier-receipts')->controller(SupplierReceiptController::class)->group(function () {
        Route::get('', 'index');
        Route::post('', 'store');
        Route::get('{supplier_receipt}', 'show')->whereNumber('supplier_receipt');
    });

    Route::prefix('procurement')->controller(ProcurementController::class)->group(function () {
        Route::get('suppliers', 'suppliers');
        Route::post('suppliers', 'createSupplier');
        Route::patch('suppliers/{supplier}', 'updateSupplier')->whereNumber('supplier');
        Route::get('purchase-orders', 'orders');
        Route::post('purchase-orders', 'createOrder');
        Route::get('purchase-orders/{order}', 'order')->whereNumber('order');
        Route::put('purchase-orders/{order}', 'replaceOrder')->whereNumber('order');
    });

    Route::prefix('inventory')->controller(InventoryController::class)->group(function () {
        foreach (['items', 'locations', 'lots'] as $resource) {
            Route::get($resource, 'definitions')->defaults('resource', $resource);
            Route::post($resource, 'createDefinition')->defaults('resource', $resource);
        }
        Route::patch('items/{item}/low-stock-threshold', 'setLowStockThreshold')->whereNumber('item');
        Route::get('movements', 'movements');
        Route::post('movements', 'record');
        Route::post('movements/{movement}/corrections', 'correct')->whereNumber('movement');
        Route::get('balances', 'balances');
    });

    Route::controller(\App\Http\Controllers\Api\InsuranceRemittanceAdviceController::class)->prefix('insurance/remittances')->group(function () {
        Route::get('', 'index');
        Route::post('', 'store');
        Route::get('{advice}', 'show')->whereNumber('advice');
        Route::get('{advice}/lines', 'lines')->whereNumber('advice');
        Route::post('{advice}/corrections', 'correct')->whereNumber('advice');
    });
    Route::get('patients/{patient}/insurance-claims', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'index'])->whereNumber('patient');
    Route::post('patients/{patient}/insurance-claims', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'store'])->whereNumber('patient');
    Route::get('patients/{patient}/insurance-claims/{claim}', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'show'])->whereNumber('patient')->whereNumber('claim');
    Route::patch('patients/{patient}/insurance-claims/{claim}', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'update'])->whereNumber('patient')->whereNumber('claim');
    Route::post('patients/{patient}/insurance-claims/{claim}/lines', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'addLine'])->whereNumber('patient')->whereNumber('claim');
    Route::patch('patients/{patient}/insurance-claims/{claim}/lines/{line}', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'updateLine'])->whereNumber('patient')->whereNumber('claim')->whereNumber('line');
    Route::delete('patients/{patient}/insurance-claims/{claim}/lines/{line}', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'removeLine'])->whereNumber('patient')->whereNumber('claim')->whereNumber('line');
    Route::post('patients/{patient}/insurance-claims/{claim}/readiness', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'validateReadiness'])->whereNumber('patient')->whereNumber('claim');
    Route::post('patients/{patient}/insurance-claims/{claim}/cancel', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'cancel'])->whereNumber('patient')->whereNumber('claim');
    Route::post('patients/{patient}/insurance-claims/{claim}/submissions', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'submit'])->whereNumber('patient')->whereNumber('claim');
    Route::post('patients/{patient}/insurance-claims/{claim}/corrections', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'createCorrection'])->whereNumber('patient')->whereNumber('claim');
    Route::get('patients/{patient}/insurance-claims/{claim}/submissions', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'submissions'])->whereNumber('patient')->whereNumber('claim');
    Route::get('patients/{patient}/insurance-claims/{claim}/events', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'events'])->whereNumber('patient')->whereNumber('claim');
    Route::post('patients/{patient}/insurance-claims/{claim}/responses', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'recordResponse'])->whereNumber('patient')->whereNumber('claim');
    Route::get('patients/{patient}/insurance-claims/{claim}/responses', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'responses'])->whereNumber('patient')->whereNumber('claim');
    Route::post('patients/{patient}/insurance-claims/{claim}/appeals', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'createAppeal'])->whereNumber('patient')->whereNumber('claim');
    Route::get('patients/{patient}/insurance-claims/{claim}/appeals', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'appealHistory'])->whereNumber('patient')->whereNumber('claim');
    Route::post('patients/{patient}/insurance-claims/{claim}/appeals/{appeal}/submissions', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'submitAppeal'])->whereNumber('patient')->whereNumber('claim')->whereNumber('appeal');
    Route::post('patients/{patient}/insurance-claims/{claim}/appeals/{appeal}/responses', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'recordAppealResponse'])->whereNumber('patient')->whereNumber('claim')->whereNumber('appeal');
    Route::post('patients/{patient}/insurance-claims/{claim}/appeals/{appeal}/withdraw', [\App\Http\Controllers\Api\InsuranceClaimController::class, 'withdrawAppeal'])->whereNumber('patient')->whereNumber('claim')->whereNumber('appeal');
    Route::controller(\App\Http\Controllers\Api\InsurancePriorAuthorizationController::class)->prefix('patients/{patient}/insurance-prior-authorizations')->whereNumber('patient')->group(function () {
        Route::get('', 'index');
        Route::post('', 'store');
        Route::get('{authorization}', 'show')->whereNumber('authorization');
        Route::patch('{authorization}', 'update')->whereNumber('authorization');
        Route::post('{authorization}/requests', 'request')->whereNumber('authorization');
        Route::post('{authorization}/decisions', 'decision')->whereNumber('authorization');
        Route::post('{authorization}/claim', 'linkClaim')->whereNumber('authorization');
        Route::post('{authorization}/expire', 'expire')->whereNumber('authorization');
        Route::post('{authorization}/cancel', 'cancel')->whereNumber('authorization');
        Route::get('{authorization}/history', 'history')->whereNumber('authorization');
        Route::post('{authorization}/evidence', 'linkEvidence')->whereNumber('authorization');
        Route::get('{authorization}/evidence', 'evidence')->whereNumber('authorization');
    });
    Route::get('patients/{patient}/insurance-estimates', [\App\Http\Controllers\Api\InsuranceEstimateController::class, 'index'])->whereNumber('patient');
    Route::post('patients/{patient}/insurance-estimates', [\App\Http\Controllers\Api\InsuranceEstimateController::class, 'store'])->whereNumber('patient');
    Route::get('patients/{patient}/insurance-estimates/{estimate}', [\App\Http\Controllers\Api\InsuranceEstimateController::class, 'show'])->whereNumber('patient')->whereNumber('estimate');
    Route::post('patients/{patient}/insurance-estimates/{estimate}/supersede', [\App\Http\Controllers\Api\InsuranceEstimateController::class, 'supersede'])->whereNumber('patient')->whereNumber('estimate');
    Route::post('treatment-plans/{treatment_plan}/items/{item}/insurance-estimates', [TreatmentPlanController::class, 'createItemEstimate'])->whereNumber('treatment_plan')->whereNumber('item');
    Route::post('treatment-plans/{treatment_plan}/patient-publication', [TreatmentPlanController::class, 'publishForPatient'])->whereNumber('treatment_plan');
    Route::delete('treatment-plans/{treatment_plan}/patient-publication', [TreatmentPlanController::class, 'revokePatientPublication'])->whereNumber('treatment_plan');
    Route::controller(\App\Http\Controllers\Api\InsuranceBenefitController::class)->group(function () {
        Route::get('insurance/plan-versions/{version}/benefits', 'planIndex')->whereNumber('version');
        Route::post('insurance/plan-versions/{version}/benefits', 'planStore')->whereNumber('version');
        Route::get('insurance/plan-versions/{version}/benefits/{benefit}/details', 'planDetails')->whereNumber('version')->whereNumber('benefit');
        Route::get('patients/{patient}/insurance-associations/{association}/benefits', 'patientIndex')->whereNumber('patient')->whereNumber('association');
        Route::post('patients/{patient}/insurance-associations/{association}/benefits', 'patientStore')->whereNumber('patient')->whereNumber('association');
        Route::get('patients/{patient}/insurance-associations/{association}/benefits/{benefit}/details', 'patientDetails')->whereNumber('patient')->whereNumber('association')->whereNumber('benefit');
    });

    Route::controller(\App\Http\Controllers\Api\InsuranceDocumentController::class)->group(function () {
        Route::get('insurance/documents', 'index');
        Route::post('insurance/documents', 'store');
        Route::get('patients/{patient}/insurance-documents', 'index')->whereNumber('patient');
        Route::post('patients/{patient}/insurance-documents', 'store')->whereNumber('patient');
        Route::get('insurance/documents/{document}', 'show')->whereNumber('document');
        Route::get('insurance/documents/{document}/download', 'download')->whereNumber('document');
        Route::post('patients/{patient}/documents/{document}/versions', 'clinicalVersion')->whereNumber('patient')->whereNumber('document');
        Route::post('insurance/documents/{document}/versions', 'version')->whereNumber('document');
        Route::post('insurance/documents/{document}/archive', 'archive')->whereNumber('document');
        Route::delete('insurance/documents/{document}', 'destroy')->whereNumber('document')->withTrashed();
        Route::post('document-evidence/{document}/links', 'link')->whereNumber('document')->withTrashed();
        Route::post('document-evidence/{document}/holds', 'hold')->whereNumber('document')->withTrashed();
        Route::post('document-evidence/{document}/quarantine', 'quarantine')->whereNumber('document');
    });

    Route::prefix('patients/{patient}/insurance-associations')->whereNumber('patient')->controller(\App\Http\Controllers\Api\PatientInsuranceController::class)->group(function () {
        Route::get('', 'index');
        Route::post('', 'store');
        Route::get('{association}', 'show')->whereNumber('association');
        Route::patch('{association}', 'update')->whereNumber('association');
        Route::get('{association}/history', 'history')->whereNumber('association');
        Route::get('{association}/policy-revisions', 'policies')->whereNumber('association');
        Route::post('{association}/policy-revisions', 'revisePolicy')->whereNumber('association');
        Route::get('{association}/policy-revisions/{revision}/identifiers', 'identifiers')->whereNumber('association')->whereNumber('revision');
        Route::get('{association}/checks', 'checks')->whereNumber('association');
        Route::post('{association}/checks', 'recordCheck')->whereNumber('association');
        Route::get('{association}/checks/{check}/details', 'checkDetails')->whereNumber('association')->whereNumber('check');
    });

    Route::prefix('insurance')->controller(\App\Http\Controllers\Api\InsuranceCatalogController::class)->group(function () {
        Route::get('insurers', 'indexInsurers');
        Route::post('insurers', 'storeInsurer');
        Route::get('insurers/{insurer}', 'showInsurer')->whereNumber('insurer');
        Route::patch('insurers/{insurer}', 'updateInsurer')->whereNumber('insurer');
        Route::delete('insurers/{insurer}', 'archiveInsurer')->whereNumber('insurer');
        Route::get('insurers/{insurer}/plans', 'indexPlans')->whereNumber('insurer');
        Route::post('insurers/{insurer}/plans', 'storePlan')->whereNumber('insurer');
        Route::get('plans/{plan}', 'showPlan')->whereNumber('plan');
        Route::patch('plans/{plan}', 'updatePlan')->whereNumber('plan');
        Route::delete('plans/{plan}', 'archivePlan')->whereNumber('plan');
        Route::get('plans/{plan}/versions', 'indexVersions')->whereNumber('plan');
        Route::post('plans/{plan}/versions', 'storeVersion')->whereNumber('plan');
        Route::get('plan-versions/{version}', 'showVersion')->whereNumber('version');
        Route::patch('plan-versions/{version}', 'updateVersion')->whereNumber('version');
        Route::delete('plan-versions/{version}', 'withdrawVersion')->whereNumber('version');
        Route::post('plan-versions/{version}/review', 'reviewVersion')->whereNumber('version');
        Route::post('plan-versions/{version}/publish', 'publishVersion')->whereNumber('version');
    });

    Route::get('/user', function (Request $request, TenantContext $context) {
        return ApiResponse::success(
            data: array_merge($request->user()->loadMissing('roles.permissions')->toArray(), [
                'current_tenant_id' => $context->requireId(),
            ]),
            message: 'Authenticated user retrieved.',
            request: $request,
        );
    });

    Route::controller(\App\Http\Controllers\Api\InsurerObligationController::class)->prefix('insurance/obligations')->group(function () {
        Route::get('', 'index');
        Route::post('', 'store');
        Route::get('{obligation}', 'show')->whereNumber('obligation');
        Route::post('{obligation}/approve', 'approve')->whereNumber('obligation');
    });

    Route::controller(\App\Http\Controllers\Api\InsurerReceiptController::class)->prefix('insurance/receipts')->group(function () {
        Route::get('', 'index');
        Route::post('', 'store');
        Route::get('{receipt}', 'show')->whereNumber('receipt');
        Route::post('{receipt}/verification', 'verify')->whereNumber('receipt');
    });

    Route::get('dashboard/summary', [DashboardController::class, 'summary']);

    Route::get('reports/appointments', [ReportController::class, 'appointments']);
    Route::get('reports/providers', [ReportController::class, 'providers']);
    Route::get('reports/treatments', [ReportController::class, 'treatments']);
    Route::get('reports/billing', [ReportController::class, 'billing']);
    Route::get('reports/insurance', [ReportController::class, 'insurance']);

    Route::get('appointment-locations', [AppointmentLocationController::class, 'index']);
    Route::get('dentists/{dentist}/availability', [ProviderAvailabilityController::class, 'show']);
    Route::put('dentists/{dentist}/availability', [ProviderAvailabilityController::class, 'update']);

    Route::get('dental-chart/metadata', [DentalChartController::class, 'metadata']);
    Route::get('patients/{patient}/documents', [PatientDocumentController::class, 'index']);
    Route::get('patients/{patient}/intake-submissions', [\App\Http\Controllers\Api\PatientIntakeSubmissionController::class, 'index'])->whereNumber('patient');
    Route::get('patients/{patient}/intake-submissions/{submissionRef}', [\App\Http\Controllers\Api\PatientIntakeSubmissionController::class, 'show'])->whereNumber('patient')->whereUuid('submissionRef');
    Route::get('patients/{patient}/contacts', [\App\Http\Controllers\Api\PatientContactController::class, 'index']);
    Route::post('patients/{patient}/contacts', [\App\Http\Controllers\Api\PatientContactController::class, 'store']);
    Route::post('patients/{patient}/contacts/{contact}/verify', [\App\Http\Controllers\Api\PatientContactController::class, 'verify'])->whereNumber('contact');
    Route::delete('patients/{patient}/contacts/{contact}', [\App\Http\Controllers\Api\PatientContactController::class, 'destroy'])->whereNumber('contact');
    Route::post('patients/{patient}/documents', [PatientDocumentController::class, 'store']);
    Route::get('patients/{patient}/documents/{document}', [PatientDocumentController::class, 'show']);
    Route::get('patients/{patient}/documents/{document}/download', [PatientDocumentController::class, 'download']);
    Route::post('patients/{patient}/documents/{document}/patient-access', [PatientDocumentController::class, 'grantPatientAccess'])->whereNumber('patient')->whereNumber('document');
    Route::delete('patients/{patient}/documents/{document}/patient-access/{grant}', [PatientDocumentController::class, 'revokePatientAccess'])->whereNumber('patient')->whereNumber('document')->whereNumber('grant');
    Route::post('patients/{patient}/documents/{document}/archive', [PatientDocumentController::class, 'archive']);
    Route::delete('patients/{patient}/documents/{document}', [PatientDocumentController::class, 'destroy'])->withTrashed();
    Route::get('patients/{patient}/treatment-plans', [TreatmentPlanController::class, 'index']);
    Route::post('patients/{patient}/treatment-plans', [TreatmentPlanController::class, 'store']);
    Route::get('treatment-plans/{treatment_plan}', [TreatmentPlanController::class, 'show']);
    Route::match(['put', 'patch'], 'treatment-plans/{treatment_plan}', [TreatmentPlanController::class, 'update']);
    Route::post('treatment-plans/{treatment_plan}/items', [TreatmentPlanController::class, 'storeItem']);
    Route::match(['put', 'patch'], 'treatment-plans/{treatment_plan}/items/{item}', [TreatmentPlanController::class, 'updateItem'])->whereNumber('item');
    Route::get('patients/{patient}/dental-chart', [DentalChartController::class, 'show']);
    Route::get('patients/{patient}/dental-chart/history', [DentalChartController::class, 'history']);
    Route::get('patients/{patient}/dental-chart/revisions/{version}', [DentalChartController::class, 'revision'])->whereNumber('version');
    Route::post('patients/{patient}/dental-chart/revisions', [DentalChartController::class, 'store']);

    Route::get('audit-logs/filters', [AuditLogController::class, 'filters']);
    Route::get('audit-logs', [AuditLogController::class, 'index']);
    Route::get('audit-logs/{audit_log}', [AuditLogController::class, 'show'])->whereNumber('audit_log');

    Route::post('appointments/{appointment}/check-in', [AppointmentController::class, 'checkIn']);
    Route::post('appointments/{appointment}/complete', [AppointmentController::class, 'complete']);
    Route::post('appointments/{appointment}/cancel', [AppointmentController::class, 'cancel']);

    Route::patch('tasks/{task}/status', [TaskController::class, 'updateStatus']);

    Route::apiResource('patients', PatientController::class);
    Route::apiResource('dentists', DentistController::class);
    Route::apiResource('appointments', AppointmentController::class);
    Route::get('patient-appointment-policy', [\App\Http\Controllers\Api\PatientAppointmentPolicyController::class, 'show']);
    Route::put('patient-appointment-policy', [\App\Http\Controllers\Api\PatientAppointmentPolicyController::class, 'update']);
    Route::get('patient-appointment-requests', [\App\Http\Controllers\Api\PatientAppointmentPolicyController::class, 'requests']);
    Route::post('patient-appointment-requests/{requestRef}/review', [\App\Http\Controllers\Api\PatientAppointmentPolicyController::class, 'review'])->whereUuid('requestRef');
    // Retire the legacy patient-to-patient API; preserve records for controlled migration.
    Route::any('messages/{legacy?}', fn () => abort(410, 'Legacy messaging is retired. Use conversation threads.'));
    Route::get('conversation-threads', [\App\Http\Controllers\Api\ConversationController::class, 'index']);
    Route::get('conversation-threads/{thread}', [\App\Http\Controllers\Api\ConversationController::class, 'show'])->whereNumber('thread');
    Route::get('conversation-threads/{thread}/messages', [\App\Http\Controllers\Api\ConversationController::class, 'messages'])->whereNumber('thread');
    Route::middleware('throttle:30,1')->group(function () {
        Route::post('conversation-threads', [\App\Http\Controllers\Api\ConversationController::class, 'store']);
        Route::post('conversation-threads/{thread}/confirmations', [\App\Http\Controllers\Api\ConversationController::class, 'confirm'])->whereNumber('thread');
        Route::post('conversation-threads/{thread}/messages', [\App\Http\Controllers\Api\ConversationController::class, 'send'])->whereNumber('thread');
    });
    Route::put('users/{user}/messaging-permissions', [\App\Http\Controllers\Api\ConversationController::class, 'permissions']);
    Route::get('communication-governance/policy', [\App\Http\Controllers\Api\CommunicationGovernanceController::class, 'policy']);
    Route::put('communication-governance/policy', [\App\Http\Controllers\Api\CommunicationGovernanceController::class, 'savePolicy']);
    Route::post('users/{user}/communication-access/deactivate', [\App\Http\Controllers\Api\CommunicationGovernanceController::class, 'deactivate']);
    Route::get('conversation-threads/{thread}/history', [\App\Http\Controllers\Api\CommunicationGovernanceController::class, 'history'])->whereNumber('thread');
    Route::middleware('throttle:30,1')->group(function () {
        foreach (['handoff', 'escalate', 'resolve', 'archive', 'hold', 'redact', 'export'] as $action) {
            Route::post('conversation-threads/{thread}/'.$action, [\App\Http\Controllers\Api\CommunicationGovernanceController::class, $action])->whereNumber('thread');
        }
    });
    Route::get('patients/{patient}/messaging-preferences', [\App\Http\Controllers\Api\ConversationController::class, 'preferences']);
    Route::put('patients/{patient}/messaging-preferences', [\App\Http\Controllers\Api\ConversationController::class, 'savePreference']);
    Route::get('patients/{patient}/communication-consents/current', [\App\Http\Controllers\Api\CommunicationConsentController::class, 'current']);
    Route::get('patients/{patient}/communication-consents', [\App\Http\Controllers\Api\CommunicationConsentController::class, 'index']);
    Route::post('patients/{patient}/communication-consents', [\App\Http\Controllers\Api\CommunicationConsentController::class, 'store']);
    Route::get('patients/{patient}/operational-notice-bases', [\App\Http\Controllers\Api\CommunicationConsentController::class, 'notices']);
    Route::post('patients/{patient}/operational-notice-bases', [\App\Http\Controllers\Api\CommunicationConsentController::class, 'storeNotice']);
    Route::apiResource('referrals', ReferralController::class);
    Route::apiResource('users', UserController::class);
    Route::apiResource('treatments', TreatmentController::class);
    Route::apiResource('invoices', InvoiceController::class)->except('destroy');
    Route::apiResource('payments', PaymentController::class)->only(['index', 'store', 'show']);
    Route::get('invoices/{invoice}/payment-links', [PaymentLinkController::class, 'index']);
    Route::get('patients/{patient}/communications', [\App\Http\Controllers\Api\CommunicationController::class, 'patient']);
    Route::get('appointments/{appointment}/communications', [\App\Http\Controllers\Api\CommunicationController::class, 'appointment']);
    Route::get('invoices/{invoice}/communications', [\App\Http\Controllers\Api\CommunicationController::class, 'index']);
    Route::post('invoices/{invoice}/payment-links', [PaymentLinkController::class, 'store']);
    Route::get('payment-links/{payment_link}', [PaymentLinkController::class, 'show']);
    Route::post('payment-links/{payment_link}/cancel', [PaymentLinkController::class, 'cancel']);
    Route::post('payment-links/{payment_link}/refresh', [PaymentLinkController::class, 'refresh']);
    Route::apiResource('clinical-notes', ClinicalNoteController::class);
    Route::apiResource('tasks', TaskController::class);

    Route::middleware(RequireAdminRole::class)->group(function () {
        Route::apiResource('roles', RoleController::class);
        Route::get('permissions', [RoleController::class, 'permissions']);
        Route::put('roles/{role}/permissions', [RoleController::class, 'updatePermissions']);
        Route::put('users/{user}/roles', [RoleController::class, 'updateUserRoles']);
    });

    Route::put('patients/{patient}/update', [PatientController::class, 'update']);
    Route::delete('patients/{patient}/delete', [PatientController::class, 'destroy']);
});
