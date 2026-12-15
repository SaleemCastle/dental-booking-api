<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PatientApiToken extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'abilities' => 'array',
        'expires_at' => 'immutable_datetime',
        'last_used_at' => 'immutable_datetime',
        'revoked_at' => 'immutable_datetime',
    ];

    public function principal()
    {
        return $this->belongsTo(PatientPrincipal::class, 'patient_principal_id');
    }
}
