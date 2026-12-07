<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffNotification extends Model
{
    use BelongsToTenant;

    public const APPOINTMENT_ACTIVITY = 'appointment.activity';

    public const MESSAGE_RECEIVED = 'message.received';

    public const TASK_ASSIGNED = 'task.assigned';

    public const TASK_REASSIGNED = 'task.reassigned';

    public const TASK_DUE_DATE_CHANGED = 'task.due_date_changed';

    public const INVENTORY_LOW_STOCK = 'inventory.low_stock';

    public const INVENTORY_LOT_EXPIRING = 'inventory.lot_expiring';

    public const SUPPLIER_CREATED = 'procurement.supplier_created';

    public const SUPPLIER_STATUS_CHANGED = 'procurement.supplier_status_changed';

    public const PURCHASE_ORDER_CREATED = 'procurement.purchase_order_created';

    public const PURCHASE_ORDER_REPLACED = 'procurement.purchase_order_replaced';

    public const SUPPLIER_RECEIPT_RECORDED = 'procurement.supplier_receipt_recorded';

    public const SUPPLIER_INVOICE_RECORDED = 'procurement.supplier_invoice_recorded';

    public const PRIOR_AUTHORIZATION_STATUS_CHANGED = 'insurance.prior_authorization_status_changed';

    public const INSURANCE_CLAIM_STATUS_CHANGED = 'insurance.claim_status_changed';

    public const TASK_TYPES = [self::TASK_ASSIGNED, self::TASK_REASSIGNED, self::TASK_DUE_DATE_CHANGED];

    public const OPERATIONAL_TYPES = [
        self::INVENTORY_LOW_STOCK, self::INVENTORY_LOT_EXPIRING,
        self::SUPPLIER_CREATED, self::SUPPLIER_STATUS_CHANGED, self::PURCHASE_ORDER_CREATED,
        self::PURCHASE_ORDER_REPLACED, self::SUPPLIER_RECEIPT_RECORDED, self::SUPPLIER_INVOICE_RECORDED,
        self::PRIOR_AUTHORIZATION_STATUS_CHANGED, self::INSURANCE_CLAIM_STATUS_CHANGED,
    ];

    public const ALL_TYPES = [
        self::APPOINTMENT_ACTIVITY, self::MESSAGE_RECEIVED, ...self::TASK_TYPES, ...self::OPERATIONAL_TYPES,
    ];

    public const UPDATED_AT = null;

    protected $fillable = ['recipient_user_id', 'appointment_id', 'patient_id', 'type', 'event_key',
        'conversation_thread_id', 'conversation_message_id', 'task_id', 'task_assignment_revision', 'source_kind', 'source_id'];

    protected $casts = ['created_at' => 'immutable_datetime', 'read_at' => 'immutable_datetime'];

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }

    public function conversationThread(): BelongsTo
    {
        return $this->belongsTo(ConversationThread::class);
    }

    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }
}
