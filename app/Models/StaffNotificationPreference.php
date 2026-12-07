<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class StaffNotificationPreference extends Model
{
    use BelongsToTenant;

    protected $guarded = ['id', 'tenant_id', 'recipient_user_id', 'type', 'channel'];

    protected $casts = ['enabled' => 'boolean'];
}
