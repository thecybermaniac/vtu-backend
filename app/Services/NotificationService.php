<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    // Expo's push endpoint. No API key is required for Expo-managed projects.
    private const EXPO_PUSH_URL = 'https://exp.host/--/api/v2/push/send';

    /**
     * The single method you call from anywhere in your backend.
     *
     * Example — from WalletService after crediting a wallet:
     *   app(NotificationService::class)->send(
     *       $user,
     *       'Wallet Funded',
     *       '₦5,000 has been added to your uTill wallet.',
     *       'transaction',
     *       ['txn_id' => $transaction->id, 'amount' => 5000, 'direction' => 'credit']
     *   );
     *
     * Example — from a task completion:
     *   app(NotificationService::class)->send(
     *       $user,
     *       'Task Completed 🎉',
     *       'You earned ₦50 for completing your profile.',
     *       'task',
     *       ['task_id' => $task->id, 'reward' => 50]
     *   );
     *
     * @param User   $user   The recipient.
     * @param string $title  Short headline shown in the push banner.
     * @param string $body   Longer description shown below the title.
     * @param string $type   Grouping label: transaction | task | promo | security | system
     * @param array  $data   Any extra JSON payload the app needs to deep-link correctly.
     */
    public function send(
        User $user,
        string $title,
        string $body,
        string $type = 'general',
        array $data = []
    ): void {
        // Step 1 — Always persist to the database.
        // This is what the Notifications screen reads from.
        // Even if the user has no push token (e.g. denied permission),
        // they can still see the notification in-app.
        $user->notifications()->create([
            'title' => $title,
            'body'  => $body,
            'type'  => $type,
            'data'  => $data,
        ]);

        // Step 2 — Attempt to deliver a push notification to their device(s).
        // A user could be logged in on multiple devices, so we grab all their tokens.
        $tokens = $user->pushTokens()->pluck('token');

        if ($tokens->isEmpty()) {
            // No devices registered — nothing more to do.
            // The notification is still saved in the DB for in-app viewing.
            return;
        }

        // Build one message object per token.
        // Expo accepts a batch (array of messages) in a single request.
        $messages = $tokens->map(fn($token) => [
            'to'    => $token,
            'title' => $title,
            'body'  => $body,
            'data'  => $data,   // This is forwarded to the app as notification.request.content.data
            'sound' => 'default',
            // 'badge' => 1,    // Uncomment to set iOS badge count
            // 'channelId' => 'default',  // Required for Android — set up in Expo config
        ])->values()->all();

        try {
            $response = Http::withHeaders([
                'Accept'       => 'application/json',
                'Content-Type' => 'application/json',
                // Add 'Authorization' here if you upgrade to Expo's enhanced push receipts
            ])->post(self::EXPO_PUSH_URL, $messages);

            // Log any delivery errors from Expo (e.g. invalid token, app uninstalled)
            if ($response->failed()) {
                Log::warning('Expo push delivery failed', [
                    'user_id'  => $user->id,
                    'status'   => $response->status(),
                    'response' => $response->body(),
                ]);
            }
        } catch (\Throwable $e) {
            // Never crash the caller just because push failed.
            // The DB record was already saved — the user will still see it in-app.
            Log::error('Expo push exception', [
                'user_id' => $user->id,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    /**
     * Convenience method for broadcasting a notification to multiple users at once.
     * Useful for promos, system announcements, etc.
     *
     * Example:
     *   $users = User::where('is_active', true)->get();
     *   app(NotificationService::class)->sendToMany(
     *       $users,
     *       'uTill is down for maintenance',
     *       'We\'ll be back online by 2 AM WAT.',
     *       'system'
     *   );
     */
    public function sendToMany(
        Collection $users,
        string $title,
        string $body,
        string $type = 'system',
        array $data = []
    ): void {
        foreach ($users as $user) {
            $this->send($user, $title, $body, $type, $data);
        }
    }
}