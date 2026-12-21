<?php

namespace Tests\Feature;

use App\Models\Invoice;
use App\Models\Patient;
use App\Models\PatientPrincipal;
use App\Models\PatientPrincipalLink;
use App\Models\PaymentProviderConfiguration;
use App\Models\Tenant;
use App\Models\User;
use App\Services\PatientApiTokenService;
use App\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Fakes\FakePaymentProvider;
use Tests\TestCase;

class PatientBillingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(FakePaymentProvider::class, new FakePaymentProvider);
        config(['billing.providers.handypay' => FakePaymentProvider::class]);
    }

    public function test_patient_billing_is_owned_read_only_and_checkout_amount_is_server_calculated(): void
    {
        $tenant = Tenant::factory()->create();
        $staff = User::factory()->forTenant($tenant)->create();
        [$patient, $otherPatient] = app(TenantContext::class)->run($tenant, fn () => [Patient::factory()->create(), Patient::factory()->create()]);
        $principal = new PatientPrincipal;
        $principal->email = fake()->unique()->safeEmail();
        $principal->password = 'Correct-password-123';
        $principal->status = 'active';
        $principal->email_verified_at = now();
        $principal->save();
        $ref = (string) Str::uuid();
        app(TenantContext::class)->run($tenant, fn () => PatientPrincipalLink::create([
            'public_id' => $ref, 'tenant_id' => $tenant->id, 'patient_id' => $patient->id,
            'patient_principal_id' => $principal->id, 'relationship_type' => 'self', 'status' => 'active',
            'verification_method' => 'in_person', 'verified_by_user_id' => $staff->id, 'verified_at' => now(),
        ]));
        $token = app(PatientApiTokenService::class)->issue($principal, 'billing-test')['plain_text_token'];
        [$invoice, $foreign] = app(TenantContext::class)->run($tenant, function () use ($tenant, $patient, $otherPatient): array {
            PaymentProviderConfiguration::create([
                'provider' => 'handypay', 'credentials' => ['api_key' => 'hp_test_clinic_secret', 'webhook_secret' => 'webhook-secret'],
                'success_url' => 'https://clinic.example.test/complete', 'cancel_url' => 'https://clinic.example.test/cancel', 'enabled' => true,
            ]);

            return [
                Invoice::factory()->issued()->create(['patient_id' => $patient->id, 'amount_due' => '85.00']),
                Invoice::factory()->issued()->create(['patient_id' => $otherPatient->id]),
            ];
        });

        $base = "/api/patient/v1/patients/$ref";
        $invoiceResponse = $this->withToken($token)->getJson("$base/invoices")->assertOk()
            ->assertJsonPath('data.invoices.0.amount_due', '85.00')
            ->assertJsonPath('data.invoices.0.invoice_ref', $invoice->id)
            ->assertJsonMissingPath('data.invoices.0.id')->assertJsonMissingPath('data.invoices.0.patient_id');
        $this->assertStringContainsString('private', $invoiceResponse->headers->get('Cache-Control'));
        $this->assertStringContainsString('no-store', $invoiceResponse->headers->get('Cache-Control'));
        $this->withToken($token)->postJson("$base/invoices/{$invoice->id}/checkout", [
            'idempotency_key' => 'patient-checkout-1', 'amount' => '0.01',
        ])->assertUnprocessable();
        $this->withToken($token)->postJson("$base/invoices/{$foreign->id}/checkout", ['idempotency_key' => 'foreign-checkout'])->assertNotFound();
        $response = $this->withToken($token)->postJson("$base/invoices/{$invoice->id}/checkout", ['idempotency_key' => 'patient-checkout-1'])
            ->assertOk()->assertJsonPath('data.checkout.amount', '85.00')->assertJsonPath('data.checkout.currency', 'USD');
        $this->assertStringStartsWith('https://', $response->json('data.checkout.checkout_url'));
        $this->assertNotNull($response->json('data.checkout.expires_at'));
    }
}
