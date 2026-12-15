<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;

class PatientIntakeSubmission extends Model
{
    use BelongsToTenant;

    public $timestamps = false;

    protected $guarded = ['*'];

    protected $casts = [
        'answers' => 'encrypted:array', 'consented_at' => 'immutable_datetime', 'submitted_at' => 'immutable_datetime',
    ];
}
