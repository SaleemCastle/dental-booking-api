<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\StaffNotificationResource;
use App\Services\StaffNotificationInbox;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StaffNotificationController extends Controller
{
    public function index(Request $request, StaffNotificationInbox $inbox): JsonResponse
    {
        $query = $inbox->visible($request->user());
        $input = $request->validate([
            'filter' => ['sometimes', 'string', Rule::in(['all', 'unread'])],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $page = $query->when(($input['filter'] ?? 'all') === 'unread', fn ($query) => $query->whereNull('read_at'))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($input['per_page'] ?? 25);
        $page->through(fn ($notification) => new StaffNotificationResource($notification));

        return ApiResponse::success($page)->header('Cache-Control', 'private, no-store');
    }

    public function unreadCount(Request $request, StaffNotificationInbox $inbox): JsonResponse
    {
        $count = $inbox->visible($request->user())->whereNull('read_at')->count();

        return ApiResponse::success(['unread_count' => $count])->header('Cache-Control', 'private, no-store');
    }

    public function read(Request $request, string $id, StaffNotificationInbox $inbox): JsonResponse
    {
        $this->requireEmptyInput($request);
        $notification = $inbox->markRead($request->user(), $id);

        return ApiResponse::success([
            'id' => $notification->id,
            'read_at' => $notification->read_at->toISOString(),
        ])->header('Cache-Control', 'private, no-store');
    }

    public function readAll(Request $request, StaffNotificationInbox $inbox): JsonResponse
    {
        $this->requireEmptyInput($request);

        return ApiResponse::success($inbox->markAllRead($request->user()))->header('Cache-Control', 'private, no-store');
    }

    private function requireEmptyInput(Request $request): void
    {
        if ($request->all() !== []) {
            throw ValidationException::withMessages(['input' => ['This operation does not accept input.']]);
        }
    }
}
