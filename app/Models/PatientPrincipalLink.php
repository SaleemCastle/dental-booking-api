<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class PatientPrincipalLink extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = [
        'verified_at' => 'immutable_datetime',
        'authority_verified_at' => 'immutable_datetime',
        'authority_expires_at' => 'immutable_datetime',
        'revoked_at' => 'immutable_datetime',
    ];

    public function principal()
    {
        return $this->belongsTo(PatientPrincipal::class, 'patient_principal_id');
    }

    public function patient()
    {
        return $this->belongsTo(Patient::class);
    }
}
