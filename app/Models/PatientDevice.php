<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

final class PatientDevice extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['patient_principal_id', 'token_encrypted', 'token_hash'];

    protected $casts = ['last_registered_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime'];

    public function subscriptions()
    {
        return $this->hasMany(PatientDeviceSubscription::class);
    }
}
