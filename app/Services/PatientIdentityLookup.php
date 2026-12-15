<?php

namespace App\Services;

use Illuminate\Support\Str;
use RuntimeException;

final class PatientIdentityLookup
{
    public function normalize(string $email): string
    {
        return Str::lower(trim($email));
    }

    public function hash(string $email): string
    {
        $key = config('patient_portal.lookup_key') ?: config('app.key');
        if (! is_string($key) || $key === '') {
            throw new RuntimeException('Patient identity lookup requires an application encryption key.');
        }

        return hash_hmac('sha256', $this->normalize($email), $key);
    }
}
