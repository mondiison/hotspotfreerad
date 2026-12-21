<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PushDeviceToken;
use App\Services\NotificationDiagnostics;
use App\Support\NotificationEvents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * In-app notifications, preferences and push-token registration for the
 * mobile app (2026-12-18, Phase 4). Shared by every role -- a user only
 * ever sees and changes their own notifications and settings.
 */
class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $page = $user->notifications()->latest()->paginate(30);

        return response()->json([
            'data' => collect($page->items())->map(fn ($notification): array => [
                'id' => $notification->id,
                'event' => $notification->data['event'] ?? null,
                'title' => $notification->data['label'] ?? 'Notification',
                'body' => $notification->data['message'] ?? '',
                'read_at' => $notification->read_at?->toIso8601String(),
                'created_at' => $notification->created_at?->toIso8601String(),
            ])->values(),
            'meta' => [
                'unread_count' => $user->unreadNotifications()->count(),
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json(['unread_count' => $request->user()->unreadNotifications()->count()]);
    }

    public function markRead(Request $request, string $notification): JsonResponse
    {
        $request->user()->notifications()->whereKey($notification)->firstOrFail()->markAsRead();

        return $this->unreadCount($request);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return $this->unreadCount($request);
    }

    /**
     * Send a test notification and report every link in the chain
     * (2026-12-21). Pushes straight to Firebase, not through the queue.
     */
    public function test(Request $request, NotificationDiagnostics $diagnostics): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'checks' => $diagnostics->check($user),
            'deliveries' => $diagnostics->sendTest($user),
        ]);
    }

    public function preferences(Request $request): JsonResponse
    {
        return response()->json($this->preferencePayload($request));
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $data = $request->validate([
            'events' => ['nullable', 'array'],
            'events.*' => ['boolean'],
            'quiet_hours_start' => ['nullable', 'date_format:H:i', 'required_with:quiet_hours_end'],
            'quiet_hours_end' => ['nullable', 'date_format:H:i', 'required_with:quiet_hours_start'],
        ]);

        $user = $request->user();
        $events = collect($data['events'] ?? [])
            ->only(array_keys(NotificationEvents::catalogFor($request->user())))
            ->map(fn ($value) => (bool) $value)
            ->all();

        $user->forceFill([
            'notification_preferences' => array_merge((array) ($user->notification_preferences ?? []), $events),
            'quiet_hours_start' => $data['quiet_hours_start'] ?? null,
            'quiet_hours_end' => $data['quiet_hours_end'] ?? null,
        ])->save();

        return response()->json($this->preferencePayload($request));
    }

    public function registerPushToken(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:512'],
            'platform' => ['nullable', Rule::in(['android', 'ios'])],
        ]);

        $current = $request->user()->currentAccessToken();

        PushDeviceToken::updateOrCreate(['token' => $data['token']], [
            'user_id' => $request->user()->id,
            'personal_access_token_id' => $current instanceof PersonalAccessToken ? $current->id : null,
            'platform' => $data['platform'] ?? 'android',
        ]);

        return response()->json(['registered' => true]);
    }

    public function forgetPushToken(Request $request): JsonResponse
    {
        $data = $request->validate(['token' => ['required', 'string', 'max:512']]);

        PushDeviceToken::query()
            ->where('user_id', $request->user()->id)
            ->where('token', $data['token'])
            ->delete();

        return response()->json(['registered' => false]);
    }

    private function preferencePayload(Request $request): array
    {
        $user = $request->user();

        return [
            'events' => collect(NotificationEvents::catalogFor($user))->map(fn (array $event, string $key): array => [
                'key' => $key,
                'label' => $event['label'],
                'description' => $event['description'],
                'enabled' => NotificationEvents::enabledFor($user, $key),
            ])->values(),
            'quiet_hours_start' => $user->quiet_hours_start,
            'quiet_hours_end' => $user->quiet_hours_end,
        ];
    }
}
