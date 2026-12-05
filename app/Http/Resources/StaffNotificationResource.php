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
