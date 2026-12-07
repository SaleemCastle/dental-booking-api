<?php

namespace App\Http\Resources;

use App\Models\StaffNotification;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class StaffNotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $target = match ($this->type) {
            StaffNotification::APPOINTMENT_ACTIVITY => ['kind' => 'appointment', 'id' => (int) $this->appointment_id],
            StaffNotification::MESSAGE_RECEIVED => ['kind' => 'conversation_thread', 'id' => (int) $this->conversation_thread_id],
            StaffNotification::TASK_ASSIGNED, StaffNotification::TASK_REASSIGNED, StaffNotification::TASK_DUE_DATE_CHANGED => ['kind' => 'task', 'id' => (int) $this->task_id],
            StaffNotification::INVENTORY_LOW_STOCK => ['kind' => 'inventory_item', 'id' => (int) $this->source_id, 'href' => '/api/inventory/reports/low-stock?item_id='.(int) $this->source_id],
            StaffNotification::INVENTORY_LOT_EXPIRING => ['kind' => 'inventory_lot', 'id' => (int) $this->source_id, 'href' => '/api/inventory/reports/expiry?lot_id='.(int) $this->source_id],
            StaffNotification::SUPPLIER_CREATED, StaffNotification::SUPPLIER_STATUS_CHANGED => ['kind' => 'supplier', 'id' => (int) $this->source_id, 'href' => '/api/procurement/suppliers?id='.(int) $this->source_id],
            StaffNotification::PURCHASE_ORDER_CREATED, StaffNotification::PURCHASE_ORDER_REPLACED => ['kind' => 'purchase_order', 'id' => (int) $this->source_id, 'href' => '/api/procurement/purchase-orders/'.(int) $this->source_id],
            StaffNotification::SUPPLIER_RECEIPT_RECORDED => ['kind' => 'supplier_receipt', 'id' => (int) $this->source_id, 'href' => '/api/procurement/supplier-receipts/'.(int) $this->source_id],
            StaffNotification::SUPPLIER_INVOICE_RECORDED => ['kind' => 'supplier_invoice', 'id' => (int) $this->source_id, 'href' => '/api/procurement/supplier-invoices/'.(int) $this->source_id],
            StaffNotification::PRIOR_AUTHORIZATION_STATUS_CHANGED => ['kind' => 'prior_authorization', 'id' => (int) $this->source_id, 'href' => '/api/patients/'.(int) $this->patient_id.'/insurance-prior-authorizations/'.(int) $this->source_id],
            StaffNotification::INSURANCE_CLAIM_STATUS_CHANGED => ['kind' => 'insurance_claim', 'id' => (int) $this->source_id, 'href' => '/api/patients/'.(int) $this->patient_id.'/insurance-claims/'.(int) $this->source_id],
        };

        return [
            'id' => $this->id,
            'type' => $this->type,
            'target' => $target,
            'created_at' => $this->created_at->toISOString(),
            'read_at' => $this->read_at?->toISOString(),
        ];
    }
}
