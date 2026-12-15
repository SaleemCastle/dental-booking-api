<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class PatientAppointmentRequest extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['requested_at' => 'immutable_datetime', 'reviewed_at' => 'immutable_datetime'];

    protected $hidden = ['id', 'patient_id', 'patient_principal_link_id', 'requested_by_principal_id', 'reviewed_by_user_id'];

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }

    public function appointment()
    {
        return $this->belongsTo(Appointment::class);
    }

    public function dentist()
    {
        return $this->belongsTo(Dentist::class, 'preferred_dentist_id');
    }
}
