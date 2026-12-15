<?php

namespace App\Auth;

use Illuminate\Auth\RequestGuard;
use Illuminate\Http\Request;

final class PatientRequestGuard extends RequestGuard
{
    public function setRequest(Request $request): static
    {
        $this->user = null;

        return parent::setRequest($request);
    }
}
