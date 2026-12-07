<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;

class NotificationController extends Controller
{
    /**
     * GET /notifications
     *
     * Returns paginated notifications for the authenticated user, newest first.
     * Also returns the unread count — this is what drives the red dot on the bell icon.
     *
     * The app calls this when:
     *   - The Notifications screen mounts
     *   - The user returns to the app from background (AppState change)
     */
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $notifications = $user->notifications()
            ->latest()
            ->paginate(20);

        // Unread count is fetched in the same request so the bell badge
        // stays in sync with the list without an extra API call.
        $unreadCount = $user->notifications()
            ->where('is_read', false)
            ->count();

        return response()->json([
            'notifications' => $notifications->items(),
            'unread_count'  => $unreadCount,
            'meta' => [
                'current_page' => $notifications->currentPage(),
                'last_page'    => $notifications->lastPage(),
                'per_page'     => $notifications->perPage(),
                'total'        => $notifications->total(),
            ],
        ]);
    }

    /**
     * PATCH /notifications/{id}/read
     *
     * Marks a single notification as read.
     * Called when the user taps a notification row in the list.
     *
     * We use findOrFail scoped to the authenticated user (->notifications())
     * so one user can never mark another user's notification as read.
     */
    public function markRead(Request $request, int $id): JsonResponse
    {
        $notification = $request->user()
            ->notifications()
            ->findOrFail($id);

        // Only update if not already read — avoids unnecessary DB writes.
        if (! $notification->is_read) {
            $notification->update([
                'is_read' => true,
                'read_at' => now(),
            ]);
        }

        return response()->json(['message' => 'Marked as read']);
    }

    /**
     * PATCH /notifications/read-all
     *
     * Marks every unread notification as read in one query.
     * Called when the user taps "Mark all as read" in the header.
     *
     * IMPORTANT: This route must be registered BEFORE the /{id}/read route
     * in api.php, otherwise Laravel will try to resolve "read-all" as an {id}.
     */
    public function markAllRead(Request $request): JsonResponse
    {
        $request->user()
            ->notifications()
            ->where('is_read', false)
            ->update([
                'is_read' => true,
                'read_at' => now(),
            ]);

        return response()->json(['message' => 'All notifications marked as read']);
    }

    /**
     * POST /push-token
     *
     * Saves (or updates) the Expo push token for the current device.
     *
     * When to call this from the app:
     *   - Right after the user logs in successfully
     *   - On app launch if the user is already authenticated
     *
     * We use updateOrCreate keyed on the token value, NOT on user_id.
     * Reason: if a user reinstalls the app, they get a new token. The old
     * token row becomes orphaned (no longer valid). By keying on token value,
     * we avoid duplicates while naturally handling reinstalls.
     */
    public function storePushToken(Request $request): JsonResponse
    {
        $request->validate([
            'token'    => 'required|string',
            'platform' => 'nullable|in:ios,android',
        ]);

        $request->user()->pushTokens()->updateOrCreate(
            ['token'    => $request->token],
            ['platform' => $request->platform]
        );

        return response()->json(['message' => 'Push token saved']);
    }

    /**
     * DELETE /push-token
     *
     * Removes the push token for this device on logout.
     * This stops notifications being sent to a device after sign-out.
     * Call this from the app's logout flow, passing the current Expo token.
     */
    public function deletePushToken(Request $request): JsonResponse
    {
        $request->validate([
            'token' => 'required|string',
        ]);

        $request->user()
            ->pushTokens()
            ->where('token', $request->token)
            ->delete();

        return response()->json(['message' => 'Push token removed']);
    }
}