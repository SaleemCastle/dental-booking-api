<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Facades\Crypt;

class PatientPrincipal extends Authenticatable
{
    use HasFactory;

    protected $table = 'patient_principals';

    protected $fillable = ['email', 'password', 'status', 'email_verified_at', 'last_login_at'];

    protected $hidden = ['password', 'email_encrypted', 'email_lookup_hash', 'remember_token'];

    protected $casts = [
        'password' => 'hashed',
        'email_verified_at' => 'immutable_datetime',
        'last_login_at' => 'immutable_datetime',
    ];

    public function getEmailAttribute(): ?string
    {
        $value = $this->attributes['email_encrypted'] ?? null;

        return $value === null ? null : Crypt::decryptString($value);
    }

    public function setEmailAttribute(string $email): void
    {
        $this->attributes['email_encrypted'] = Crypt::encryptString($email);
        $this->attributes['email_lookup_hash'] = app(\App\Services\PatientIdentityLookup::class)->hash($email);
    }

    public function links()
    {
        return $this->hasMany(PatientPrincipalLink::class);
    }

    public function apiTokens()
    {
        return $this->hasMany(PatientApiToken::class);
    }
}
