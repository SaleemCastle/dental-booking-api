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

    public const TASK_TYPES = [self::TASK_ASSIGNED, self::TASK_REASSIGNED, self::TASK_DUE_DATE_CHANGED];

    public const UPDATED_AT = null;

    protected $fillable = ['recipient_user_id', 'appointment_id', 'patient_id', 'type', 'event_key',
        'conversation_thread_id', 'conversation_message_id', 'task_id', 'task_assignment_revision'];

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
