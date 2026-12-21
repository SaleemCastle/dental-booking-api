<?php

namespace App\Services;

use App\Models\CommunicationConsent;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\Patient;
use App\Models\PatientContact;
use App\Models\PatientInsurerAssociation;
use App\Models\PatientPrincipal;
use App\Models\PatientPrincipalLink;
use App\Communications\SafeTemplate;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class PatientSelfService
{
    public function __construct(private readonly PatientAuthAuditService $audit) {}

    public function resolve(PatientPrincipal $principal, int $tenantId, string $patientRef, bool $lock = false): array
    {
        $link = PatientPrincipalLink::query()
            ->where('patient_principal_id', $principal->id)
            ->where('tenant_id', $tenantId)
            ->where('public_id', $patientRef)
            ->where('status', 'active')
            ->where(fn ($query) => $query->whereNull('authority_expires_at')->orWhere('authority_expires_at', '>', now('UTC')))
            ->where(fn ($query) => $query->where('relationship_type', 'self')->orWhere(fn ($guardian) => $guardian
                ->where('relationship_type', 'guardian')->whereNotNull('authority_verified_at')->whereNotNull('authority_type')))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->firstOrFail();

        $patient = Patient::query()->active()->where('tenant_id', $tenantId)->whereKey($link->patient_id)->firstOrFail();

        return [$link, $patient];
    }

    public function profile(PatientPrincipal $principal, int $tenantId, string $patientRef): array
    {
        [$link, $patient] = $this->resolve($principal, $tenantId, $patientRef);
        $this->audit->record('patient.profile.viewed', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return $this->profileData($link, $patient);
    }

    private function profileData(PatientPrincipalLink $link, Patient $patient): array
    {
        return ['patient_ref' => $link->public_id, 'relationship' => $link->relationship_type, 'profile' => [
            'first_name' => $patient->firstName,
            'last_name' => $patient->lastName,
            'street_address' => $patient->streetAddress,
            'town' => $patient->town,
            'city' => $patient->city,
        ]];
    }

    public function updateProfile(PatientPrincipal $principal, int $tenantId, string $patientRef, array $input): array
    {
        $allowed = ['street_address', 'town', 'city'];
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages(['profile' => ['Only street_address, town and city can be updated from the patient portal.']]);
        }
        if ($input === []) {
            throw ValidationException::withMessages(['profile' => ['Supply at least one allowed profile field.']]);
        }
        $data = Validator::make($input, [
            'street_address' => ['sometimes', 'string', 'max:255', 'regex:/\S/u'],
            'town' => ['sometimes', 'string', 'max:100', 'regex:/\S/u'],
            'city' => ['sometimes', 'string', 'max:100', 'regex:/\S/u'],
        ])->validate();
        $columns = ['street_address' => 'streetAddress', 'town' => 'town', 'city' => 'city'];

        return DB::transaction(function () use ($principal, $tenantId, $patientRef, $data, $columns): array {
            [$link] = $this->resolve($principal, $tenantId, $patientRef, true);
            $patient = Patient::query()->active()->where('tenant_id', $tenantId)->whereKey($link->patient_id)->lockForUpdate()->firstOrFail();
            foreach ($data as $field => $value) {
                $patient->{$columns[$field]} = is_string($value) ? trim($value) : $value;
            }
            if ($patient->isDirty()) {
                $patient->save();
                $this->audit->record('patient.profile.updated', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);
            }

            return $this->profileData($link, $patient);
        }, 3);
    }

    public function insurance(PatientPrincipal $principal, int $tenantId, string $patientRef, array $input)
    {
        [$link, $patient] = $this->resolve($principal, $tenantId, $patientRef);
        $page = Validator::make($input, ['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100']])->validate();
        $associations = PatientInsurerAssociation::query()->with('insurer')
            ->where('tenant_id', $tenantId)->where('patient_id', $patient->id)
            ->orderBy('id')->paginate($page['per_page'] ?? 15);
        $items = $associations->getCollection()->map(function (PatientInsurerAssociation $association) use ($tenantId): array {
            $policy = DB::table('patient_insurance_policies as policy')
                ->join('patient_insurance_policy_revisions as revision', function ($join): void {
                    $join->on('revision.policy_id', '=', 'policy.id')->on('revision.version', '=', 'policy.lock_version');
                })->where('policy.tenant_id', $tenantId)->where('policy.association_id', $association->id)
                ->first(['revision.effective_date', 'revision.expiry_date']);
            $check = DB::table('patient_insurance_checks')->where('tenant_id', $tenantId)
                ->where('association_id', $association->id)->orderByDesc('id')->first(['outcome', 'checked_at']);

            return [
                'insurer_name' => $association->insurer?->name ?? $association->unverified_insurer_name,
                'provider_information_status' => $association->insurer_id === null ? 'unverified_name' : 'catalog_reference',
                'coverage_priority' => $association->coverage_priority,
                'active' => $association->active,
                'effective_date' => $policy?->effective_date,
                'expiry_date' => $policy?->expiry_date,
                'verification' => $check === null ? null : ['outcome' => $check->outcome, 'checked_at' => Carbon::parse($check->checked_at, 'UTC')->toISOString()],
            ];
        });
        $associations->setCollection($items);
        $this->audit->record('patient.insurance.viewed', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return $associations;
    }

    public function invoices(PatientPrincipal $principal, int $tenantId, string $patientRef, array $input)
    {
        [$link, $patient] = $this->resolve($principal, $tenantId, $patientRef);
        $this->assertFinancialAuthority($link, $principal, $tenantId);
        $page = Validator::make($input, ['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100']])->validate();
        $invoices = Invoice::query()->with('items')->where('tenant_id', $tenantId)->where('patient_id', $patient->id)
            ->whereIn('status', ['issued', 'partially_paid', 'paid'])->orderByDesc('issued_at')->orderByDesc('id')
            ->paginate($page['per_page'] ?? 20);
        $invoices->setCollection($invoices->getCollection()->map(fn (Invoice $invoice) => [
            // This locator is safe to expose because every checkout request is
            // re-authorized against the authenticated patient relationship.
            'invoice_ref' => $invoice->id,
            'invoice_number' => $invoice->invoice_number,
            'amount_due' => $invoice->amount_due,
            'amount_paid' => $invoice->amount_paid,
            'balance' => $invoice->balance,
            'currency' => $invoice->currency,
            'status' => $invoice->status,
            'issued_at' => $invoice->issued_at?->toISOString(),
            'due_date' => $invoice->due_date?->toDateString(),
            'items' => $invoice->items->map(fn ($item) => [
                'description' => $item->description, 'quantity' => $item->quantity,
                'unit_price' => $item->unit_price, 'line_total' => $item->line_total,
            ])->values(),
        ]));
        $this->audit->record('patient.invoices.viewed', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return $invoices;
    }

    public function receipts(PatientPrincipal $principal, int $tenantId, string $patientRef, array $input)
    {
        [$link, $patient] = $this->resolve($principal, $tenantId, $patientRef);
        $this->assertFinancialAuthority($link, $principal, $tenantId);
        $page = Validator::make($input, ['page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100']])->validate();
        $receipts = Payment::query()->with('invoice')->where('tenant_id', $tenantId)->whereHas('invoice', fn ($query) => $query->where('patient_id', $patient->id))
            ->where('status', 'paid')->orderByDesc('paid_at')->orderByDesc('id')->paginate($page['per_page'] ?? 20);
        $receipts->setCollection($receipts->getCollection()->map(fn (Payment $payment) => [
            'receipt_number' => $payment->receipt_number, 'invoice_number' => $payment->invoice?->invoice_number,
            'amount' => $payment->amount, 'currency' => $payment->currency,
            'paid_at' => $payment->paid_at?->toISOString(),
        ]));
        $this->audit->record('patient.receipts.viewed', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return $receipts;
    }

    public function createCheckout(PatientPrincipal $principal, int $tenantId, string $patientRef, int $invoiceId, array $input, PaymentLinkWorkflow $workflow): array
    {
        if (array_diff(array_keys($input), ['idempotency_key']) !== []) {
            throw ValidationException::withMessages(['payment' => ['Only idempotency_key may be supplied.']]);
        }
        $data = Validator::make($input, ['idempotency_key' => ['required', 'string', 'max:100', 'regex:/\\A[A-Za-z0-9._:-]+\\z/']])->validate();

        [$link, $patient] = $this->resolve($principal, $tenantId, $patientRef, true);
        $this->assertFinancialAuthority($link, $principal, $tenantId);
        $invoice = Invoice::query()->where('tenant_id', $tenantId)->where('patient_id', $patient->id)->whereKey($invoiceId)->firstOrFail();
        $authorization = function (Invoice $lockedInvoice) use ($principal, $tenantId, $patientRef, $patient): void {
            $current = PatientPrincipalLink::query()->where('patient_principal_id', $principal->id)->where('tenant_id', $tenantId)
                ->where('public_id', $patientRef)->where('patient_id', $patient->id)->where('status', 'active')
                ->where(fn ($query) => $query->whereNull('authority_expires_at')->orWhere('authority_expires_at', '>', now('UTC')))
                ->lockForUpdate()->firstOrFail();
            abort_unless($lockedInvoice->patient_id === $current->patient_id, 404);
            abort_if($current->relationship_type === 'guardian' && (! in_array($current->authority_type, ['legal_guardian', 'court_order'], true)
                || $current->authority_verified_at === null), 403, 'Verified financial authority is required.');
        };
        $paymentLink = $workflow->create($invoice, $data, null, patientCheckout: true, patientAuthorization: $authorization);
        $this->audit->record('patient.checkout.created', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return [
            'checkout_url' => in_array($paymentLink->status, ['active', 'pending'], true) && $paymentLink->expires_at?->isFuture() ? $paymentLink->checkout_url : null,
            'expires_at' => $paymentLink->expires_at?->toISOString(),
            'status' => $paymentLink->status,
            'amount' => $paymentLink->amount,
            'currency' => $paymentLink->currency,
        ];
    }

    private function assertFinancialAuthority(PatientPrincipalLink $link, PatientPrincipal $principal, int $tenantId): void
    {
        if ($link->relationship_type === 'self') {
            return;
        }
        if (! in_array($link->authority_type, ['legal_guardian', 'court_order'], true)
            || $link->authority_verified_at === null
            || ($link->authority_expires_at !== null && $link->authority_expires_at->isPast())) {
            $this->audit->record('patient.billing.accessed', 'denied', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id, 'reason' => 'financial_authority']);
            abort(403, 'Verified financial authority is required.');
        }
    }

    public function consents(PatientPrincipal $principal, int $tenantId, string $patientRef, array $input)
    {
        [$link, $patient] = $this->resolve($principal, $tenantId, $patientRef);
        $page = Validator::make($input, [
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'between:1,100'],
            'channel' => ['sometimes', Rule::in(['in_app', 'email', 'sms'])],
            'purpose' => ['sometimes', Rule::in(array_keys(CommunicationConsentService::SCOPES))],
        ])->validate();
        $query = CommunicationConsent::query()->where('tenant_id', $tenantId)->where('patient_id', $patient->id)
            ->when(isset($page['channel']), fn ($q) => $q->where('channel', $page['channel']))
            ->when(isset($page['purpose']), fn ($q) => $q->where('purpose', $page['purpose']))
            ->orderByDesc('id');
        $consents = $query->paginate($page['per_page'] ?? 25)->through(fn (CommunicationConsent $consent) => $this->consentSummary($consent));
        $this->audit->record('patient.consent.history_viewed', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

        return $consents;
    }

    public function recordConsent(PatientPrincipal $principal, int $tenantId, string $patientRef, array $input): CommunicationConsent
    {
        $this->assertOnlyFields($input, ['purpose', 'scope', 'channel', 'status', 'text_version', 'acknowledged_text'], 'consent');
        [$link, $patient] = $this->resolve($principal, $tenantId, $patientRef);
        $purpose = $input['purpose'] ?? null;
        $scopes = CommunicationConsentService::SCOPES;
        $scopeOptions = is_string($purpose) ? ($scopes[$purpose] ?? []) : [];
        $data = Validator::make($input, [
            'purpose' => ['required', Rule::in(array_keys($scopes))],
            'scope' => ['required', Rule::in($scopeOptions)],
            'channel' => ['required', Rule::in(['in_app', 'email', 'sms'])],
            'status' => ['required', Rule::in(['granted', 'declined', 'withdrawn'])],
            'text_version' => ['required', 'string', 'max:100', 'regex:/\S/u'],
            'acknowledged_text' => ['required', 'string', 'max:10000', 'regex:/\S/u'],
        ])->validate();

        return DB::transaction(function () use ($principal, $tenantId, $patientRef, $data): CommunicationConsent {
            [$link] = $this->resolve($principal, $tenantId, $patientRef, true);
            Patient::query()->active()->where('tenant_id', $tenantId)->whereKey($link->patient_id)->lockForUpdate()->firstOrFail();
            $version = (int) CommunicationConsent::query()->where('tenant_id', $tenantId)->where('patient_id', $link->patient_id)
                ->where('purpose', $data['purpose'])->where('scope', $data['scope'])->where('channel', $data['channel'])->max('version') + 1;
            $consent = new CommunicationConsent;
            $consent->forceFill([
                ...$data,
                'tenant_id' => $tenantId,
                'patient_id' => $link->patient_id,
                'source' => 'patient_portal',
                'capture_actor_type' => $link->relationship_type === 'guardian' ? 'guardian' : 'patient',
                'captured_by' => null,
                'captured_by_patient_id' => $link->relationship_type === 'self' ? $link->patient_id : null,
                'captured_by_patient_principal_id' => $principal->id,
                'captured_by_patient_link_id' => $link->id,
                'captured_at' => now('UTC'),
                'version' => $version,
                'evidence' => 'Authenticated patient portal action; patient relationship reference '.$link->public_id,
            ])->save();
            $this->audit->record('patient.consent.recorded', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

            return $consent->refresh();
        }, 3);
    }

    public function requestContactVerification(PatientPrincipal $principal, int $tenantId, string $patientRef, array $input): PatientContact
    {
        $this->assertOnlyFields($input, ['channel', 'address', 'authorized_events'], 'contact');
        [$link, $patient] = $this->resolve($principal, $tenantId, $patientRef);
        $data = Validator::make($input, [
            'channel' => ['required', Rule::in(['email', 'sms'])],
            'address' => ['required', 'string', 'max:254', ($input['channel'] ?? '') === 'email' ? 'email:rfc' : 'regex:/\A\+[1-9][0-9]{7,14}\z/'],
            'authorized_events' => ['required', 'array', 'min:1', 'max:'.count(SafeTemplate::DEFAULTS)],
            'authorized_events.*' => ['required', 'string', 'distinct', Rule::in(array_keys(SafeTemplate::DEFAULTS))],
        ])->validate();

        $contact = DB::transaction(function () use ($principal, $tenantId, $patientRef, $patient, $data): PatientContact {
            [$link] = $this->resolve($principal, $tenantId, $patientRef, true);
            Patient::query()->active()->where('tenant_id', $tenantId)->whereKey($patient->id)->lockForUpdate()->firstOrFail();
            $contact = PatientContact::create([
                'tenant_id' => $tenantId, 'patient_id' => $patient->id,
                'channel' => $data['channel'], 'address' => $data['channel'] === 'email' ? strtolower(trim($data['address'])) : trim($data['address']),
                'role' => 'patient', 'authorized_events' => $data['authorized_events'],
                'verified_at' => null, 'verified_by' => null, 'verification_method' => null, 'revoked_at' => null,
            ]);
            $this->audit->record('patient.contact_verification.requested', 'allowed', $principal->id, $tenantId, metadata: ['link_id' => $link->public_id]);

            return $contact;
        }, 3);

        return $contact;
    }

    private function consentSummary(CommunicationConsent $consent): array
    {
        return [
            'purpose' => $consent->purpose, 'scope' => $consent->scope, 'channel' => $consent->channel,
            'status' => $consent->status, 'version' => $consent->version, 'text_version' => $consent->text_version,
            'captured_at' => $consent->captured_at?->toISOString(),
        ];
    }

    private function assertOnlyFields(array $input, array $allowed, string $resource): void
    {
        if (array_diff(array_keys($input), $allowed) !== []) {
            throw ValidationException::withMessages([$resource => ['Unsupported patient self-service fields were supplied.']]);
        }
    }
}
