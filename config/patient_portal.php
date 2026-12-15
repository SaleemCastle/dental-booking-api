<?php

return [
    // Outbound invitation and recovery messages remain off until a provider is approved.
    'delivery_enabled' => (bool) env('PATIENT_PORTAL_DELIVERY_ENABLED', false),
    'invitation_url' => env('PATIENT_PORTAL_INVITATION_URL'),
    'password_reset_url' => env('PATIENT_PORTAL_PASSWORD_RESET_URL'),
    'invitation_ttl_minutes' => (int) env('PATIENT_PORTAL_INVITATION_TTL_MINUTES', 60),
    'password_reset_ttl_minutes' => (int) env('PATIENT_PORTAL_PASSWORD_RESET_TTL_MINUTES', 30),
    'access_token_ttl_minutes' => (int) env('PATIENT_PORTAL_ACCESS_TOKEN_TTL_MINUTES', 60),
    'lookup_key' => env('PATIENT_PORTAL_LOOKUP_KEY'),
    'auth_throttle_per_minute' => (int) env('PATIENT_PORTAL_AUTH_THROTTLE_PER_MINUTE', 5),
];
