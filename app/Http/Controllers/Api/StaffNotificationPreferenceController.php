<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StaffNotification;
use App\Services\StaffNotificationPreferenceService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StaffNotificationPreferenceController extends Controller
{
    public function index(Request $request, StaffNotificationPreferenceService $preferences): JsonResponse
    {
        return ApiResponse::success(['preferences' => $preferences->all($request->user())])
            ->header('Cache-Control', 'private, no-store');
    }

    public function update(Request $request, StaffNotificationPreferenceService $preferences): JsonResponse
    {
        $data = $request->validate([
            'event' => ['required', 'string', Rule::in(StaffNotification::ALL_TYPES)],
            'channel' => ['required', 'string', Rule::in(['in_app'])],
            'enabled' => ['required', 'boolean'],
        ]);

        return ApiResponse::success(['preference' => $preferences->set($request->user(), $data['event'], (bool) $data['enabled'])],
            'Notification preference saved.')
            ->header('Cache-Control', 'private, no-store');
    }
}
