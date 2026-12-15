<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PatientEnrollmentChallenge extends Model
{
    protected $guarded = ['id'];

    protected $casts = [
        'authority_verified_at' => 'immutable_datetime',
        'authority_expires_at' => 'immutable_datetime',
        'contact_verified_at' => 'immutable_datetime',
        'expires_at' => 'immutable_datetime',
        'consumed_at' => 'immutable_datetime',
        'revoked_at' => 'immutable_datetime',
    ];
}
