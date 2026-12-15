<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class PatientTreatmentPlanPublication extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $casts = [
        'snapshot' => 'encrypted:array', 'version' => 'integer',
        'published_at' => 'immutable_datetime', 'revoked_at' => 'immutable_datetime',
    ];

    public function plan()
    {
        return $this->belongsTo(TreatmentPlan::class, 'treatment_plan_id');
    }
}
