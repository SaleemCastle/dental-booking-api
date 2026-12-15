# Patient billing API

All endpoints require a patient bearer token and an active clinic selected through `X-Patient-Tenant`. Invoice and receipt reads are clinic scoped and limited to the authenticated principal's active patient relationship. Responses use `Cache-Control: private, no-store`.

## Invoices and receipts

- `GET /api/patient/v1/patients/{patientRef}/invoices` returns issued, partially paid, and paid invoices, with item descriptions, quantities, prices, totals, currency, status, and dates. It omits internal database identifiers, appointment identifiers, and void metadata.
- `GET /api/patient/v1/patients/{patientRef}/receipts` returns completed ledger entries (status `paid`) with receipt number, invoice number, amount, currency, and paid date. Provider references and internal payment identifiers are omitted.

Both endpoints accept `page` and `per_page` pagination parameters (1–100).

## Hosted checkout

`POST /api/patient/v1/patients/{patientRef}/invoices/{invoice}/checkout` accepts only:

```json
{"idempotency_key":"patient-checkout-001"}
```

The server checks invoice ownership and outstanding balance, then uses the configured and enabled payment provider and its hosted checkout flow. The client cannot choose an amount, currency, provider, or return URL and cannot submit card details or mark an invoice paid. A guardian must have an active, verified `legal_guardian` or `court_order` relationship; other guardian authority types cannot initiate checkout.

The checkout URL is returned only when the provider supplies an expiry in the future and no more than one hour away. Providers that do not supply a bounded expiry cannot be used for patient checkout; the attempt is retained for reconciliation and the URL is withheld. Settlement remains provider-confirmed through the existing payment callback/reconciliation path. Reusing an idempotency key returns the existing attempt and does not create another checkout.
