# P6-M4 operational alerts

Operational alerts are recipient-owned rows in the existing `staff_notifications` inbox. This feature does not send email, SMS, push, or other outbound communications. Producers write the notification and `created` audit row in the source transaction. Notification IDs are unique per clinic, recipient, source, type, and stable occurrence key; replaying a producer does not create another audit row.

## Event contract

| Type | Source | Stable occurrence key | Trigger |
| --- | --- | --- | --- |
| `inventory.low_stock` | `inventory_items` | `inventory.low_stock:{item_id}:{revision}` | First transition to usable stock less than or equal to the configured threshold. Reconciled on movements, threshold edits, and the daily scan (which catches lots aging out of usable stock). Resolving above threshold disables the current condition; a later transition increments revision. |
| `inventory.lot_expiring` | `inventory_lots` | `inventory.lot_expiring:{lot_id}:{revision}` | Positive physical lot quantity enters the inclusive UTC 30-day expiry window. Repeated scans do not repeat an active condition. |
| `procurement.supplier_created` | `procurement_suppliers` | `supplier:{id}:created` | Supplier created. |
| `procurement.supplier_status_changed` | `procurement_suppliers` | `supplier:{id}:status:{revision}` | Active status changes; same-value updates are silent. |
| `procurement.purchase_order_created` | `procurement_orders` | `purchase_order:{id}:v:1` | Draft created. |
| `procurement.purchase_order_replaced` | `procurement_orders` | `purchase_order:{id}:v:{version}` | Draft lines or notes replaced with a new version. |
| `procurement.supplier_receipt_recorded` | `procurement_supplier_receipts` | `supplier_receipt:{id}:recorded` | Physical receipt recorded. |
| `procurement.supplier_invoice_recorded` | `procurement_supplier_invoices` | `supplier_invoice:{id}:recorded` | Supplier invoice observation registered. It does not post an invoice or payable. |
| `insurance.prior_authorization_status_changed` | `insurance_prior_authorizations` | `prior_authorization:{id}:v:{lock_version}` | Prior authorization status changes. |
| `insurance.claim_status_changed` | `insurance_claims` | `insurance_claim:{id}:v:{lock_version}` | Claim status changes, including insurer response transitions. An authorization or claim status is not payment evidence. |

No alert records stock depletion or alters a purchase order, invoice, claim, payment, or payable balance. Inventory movement remains explicitly staff recorded.

## Inbox and source authorization

`GET /api/staff-notifications` and unread/read operations retain their existing contract and require exact `staff_notifications.view` or `staff_notifications.mark_read`. Each row returns only `id`, `type`, `target`, `created_at`, and `read_at`. `target` contains a safe `{kind,id,href}` deep link; it carries no supplier, patient, invoice, stock, or insurance details. Clients must handle a destination `403` or `404` as unavailable.

Operational recipients must be active clinic members with `staff_notifications.view` and the source permission: `inventory_reports.view` for inventory; `suppliers.view`, `purchase_orders.view`, `supplier_receipts.view`, or `supplier_invoices.view` for the matching procurement source; and `insurance_prior_authorizations.view` or `insurance_claims.view` plus `patients.view` for patient sources. Patient sources are additionally checked through the current patient view policy. Patient-role users are excluded. Listing, unread counts, and mark-read recheck current source tenant, current permission, and current patient authorization. Revoked access hides existing rows without deleting audit history.

## Inventory configuration and deep links

`POST /api/inventory/items` accepts optional `low_stock_threshold` as a nonnegative decimal string with at most six fractional places. `PATCH /api/inventory/items/{item}/low-stock-threshold` accepts `{ "threshold": "2.500000" }` or `{ "threshold": null }` to disable alerts. Both require `inventory.manage_catalog`; changes are audited and reconcile the current condition. `GET /api/inventory/reports/low-stock?item_id={id}` uses that item's saved threshold when `threshold` is omitted; an explicit `threshold` continues to override it.

The other target URLs use existing source reads: `/api/inventory/reports/expiry?lot_id={id}`, `/api/procurement/suppliers?id={id}`, `/api/procurement/purchase-orders/{id}`, `/api/procurement/supplier-receipts/{id}`, `/api/procurement/supplier-invoices/{id}`, `/api/patients/{patient}/insurance-prior-authorizations/{id}`, and `/api/patients/{patient}/insurance-claims/{id}`. These reads enforce their ordinary tenant and source-specific permissions.

## Verification

Focused PostgreSQL verification passed on a disposable database: 5 tests and 35 assertions across threshold transitions, low-stock and expiry replay, clinic source isolation, permission revocation, audit integrity, and concurrent threshold updates. The OpenAPI/Postman consistency suite passed 12 tests and 775 assertions. No historical sources were backfilled and no outbound notifications were dispatched.
