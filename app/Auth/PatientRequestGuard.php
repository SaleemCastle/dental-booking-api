<?php

namespace App\Auth;

use Illuminate\Auth\RequestGuard;
use Illuminate\Http\Request;

final class PatientRequestGuard extends RequestGuard
{
    public function user(): ?\Illuminate\Contracts\Auth\Authenticatable
    {
        $currentRequest = app('request');
        if ($currentRequest !== $this->request) {
            $this->setRequest($currentRequest);
        }

        return parent::user();
    }

    public function setRequest(Request $request): static
    {
        $this->user = null;

        return parent::setRequest($request);
    }
}
