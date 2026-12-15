<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class CommunicationConsent extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = ['id', 'tenant_id'];

    protected $hidden = ['captured_by_patient_principal_id', 'captured_by_patient_link_id'];

    protected $casts = ['captured_at' => 'immutable_datetime', 'version' => 'integer'];
}
