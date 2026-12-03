<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class StaffNotification extends Model
{
    use BelongsToTenant;

    public const APPOINTMENT_ACTIVITY = 'appointment.activity';

    public const UPDATED_AT = null;

    protected $fillable = ['recipient_user_id', 'appointment_id', 'patient_id', 'type', 'event_key'];

    protected $casts = ['created_at' => 'immutable_datetime', 'read_at' => 'immutable_datetime'];

    public function appointment(): BelongsTo
    {
        return $this->belongsTo(Appointment::class);
    }
}
