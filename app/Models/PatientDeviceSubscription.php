<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

final class PatientDeviceSubscription extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id', 'tenant_id'];

    protected $casts = ['opted_in_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime'];
}
