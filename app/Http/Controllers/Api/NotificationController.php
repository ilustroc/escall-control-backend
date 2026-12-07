<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserNotification;
use App\Models\UserNotificationPreference;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = UserNotification::where('user_id', $user->id)
            ->orderBy('is_read', 'asc')
            ->orderByDesc('created_at');

        if ($request->query('unread') === 'true') {
            $query->where('is_read', false);
        }

        $items = $query->limit(50)->get()->map(fn (UserNotification $n) => [
            'id' => (string) $n->id,
            'category' => $n->category,
            'categoryLabel' => $n->category_label,
            'title' => $n->title,
            'message' => $n->message,
            'timestamp' => $n->created_at?->timezone('America/Lima')->format('d/m/Y H:i') ?? '',
            'read' => (bool) $n->is_read,
            'relatedPath' => $n->related_path,
            'relatedAlertId' => $n->related_alert_id ? (string) $n->related_alert_id : null,
        ]);

        return response()->json(['data' => $items]);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $count = UserNotification::where('user_id', $request->user()->id)
            ->where('is_read', false)
            ->count();

        return response()->json(['unreadCount' => $count]);
    }

    public function markRead(int $id, Request $request): JsonResponse
    {
        $notif = UserNotification::where('user_id', $request->user()->id)->findOrFail($id);
        $notif->update([
            'is_read' => true,
            'read_at' => Carbon::now('America/Lima'),
        ]);

        return response()->json(['ok' => true, 'id' => (string) $notif->id]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        UserNotification::where('user_id', $request->user()->id)
            ->where('is_read', false)
            ->update([
                'is_read' => true,
                'read_at' => Carbon::now('America/Lima'),
            ]);

        return response()->json(['ok' => true]);
    }

    public function preferences(Request $request): JsonResponse
    {
        $prefs = UserNotificationPreference::firstOrCreate(
            ['user_id' => $request->user()->id],
            [
                'browser_enabled' => false,
                'alerts_critical' => true,
                'promises_due' => true,
                'sync_errors' => true,
                'imports_finished' => true,
                'documents_ready' => true,
            ]
        );

        return response()->json([
            'data' => [
                'browserEnabled' => (bool) $prefs->browser_enabled,
                'alertsCritical' => (bool) $prefs->alerts_critical,
                'promisesDue' => (bool) $prefs->promises_due,
                'syncErrors' => (bool) $prefs->sync_errors,
                'importsFinished' => (bool) $prefs->imports_finished,
                'documentsReady' => (bool) $prefs->documents_ready,
            ],
        ]);
    }

    public function updatePreferences(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'browserEnabled' => 'sometimes|boolean',
            'alertsCritical' => 'sometimes|boolean',
            'promisesDue' => 'sometimes|boolean',
            'syncErrors' => 'sometimes|boolean',
            'importsFinished' => 'sometimes|boolean',
            'documentsReady' => 'sometimes|boolean',
        ]);

        $prefs = UserNotificationPreference::firstOrCreate(['user_id' => $request->user()->id]);
        $prefs->update(array_filter([
            'browser_enabled' => $validated['browserEnabled'] ?? null,
            'alerts_critical' => $validated['alertsCritical'] ?? null,
            'promises_due' => $validated['promisesDue'] ?? null,
            'sync_errors' => $validated['syncErrors'] ?? null,
            'imports_finished' => $validated['importsFinished'] ?? null,
            'documents_ready' => $validated['documentsReady'] ?? null,
        ], static fn ($v) => $v !== null));

        return $this->preferences($request);
    }
}
