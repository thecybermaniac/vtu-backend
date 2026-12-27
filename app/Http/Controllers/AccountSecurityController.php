<?php

namespace App\Http\Controllers;

use App\Exceptions\InvalidCredentialsException;
use App\Exceptions\LoginThrottledException;
use App\Services\LoginGuard;
use App\Services\NotificationService;
use App\Services\SessionService;
use App\Support\WeakSecret;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

class AccountSecurityController extends Controller
{
    public function __construct(private LoginGuard $guard, private SessionService $sessions) {}

    /** GET /user/sessions: the devices signed in to this account. */
    public function sessions(Request $request): JsonResponse
    {
        $current = $request->user()->currentAccessToken()->id;

        $rows = DB::table('user_sessions as s')
            ->join('personal_access_tokens as t', 't.id', '=', 's.token_id')
            ->where('s.user_id', $request->user()->id)
            ->orderByDesc('s.created_at')
            ->get(['s.id', 's.token_id', 's.device_name', 's.platform', 's.ip_address', 's.created_at', 't.last_used_at']);

        return response()->json(['sessions' => $rows->map(fn ($r) => [
            'id'           => $r->id,
            'device_name'  => $r->device_name,
            'platform'     => $r->platform,
            'ip_address'   => $this->maskIp($r->ip_address),
            'signed_in_at' => $r->created_at,
            'last_used_at' => $r->last_used_at,
            'is_current'   => (int) $r->token_id === (int) $current,
        ])->values()]);
    }

    /** DELETE /user/sessions/{id}: sign out one other device. */
    public function revokeSession(Request $request, int $id): JsonResponse
    {
        $session = DB::table('user_sessions')->where('user_id', $request->user()->id)->where('id', $id)->first();

        if (! $session) {
            return response()->json(['error' => 'Session not found.'], 404);
        }

        if ((int) $session->token_id === (int) $request->user()->currentAccessToken()->id) {
            return response()->json(['error' => 'Use sign out for this device.'], 422);
        }

        $request->user()->tokens()->where('id', $session->token_id)->delete();

        return response()->json(['message' => 'Device signed out.']);
    }

    /** POST /user/sessions/revoke-others: sign out everywhere except this device. */
    public function revokeOthers(Request $request): JsonResponse
    {
        $count = $this->sessions->revokeAll($request->user(), $request->user()->currentAccessToken()->id);

        return response()->json(['message' => 'Signed out of other devices.', 'devices' => $count]);
    }

    /** PATCH /user/password: change the PIN. Needs the current one, counted like a login. */
    public function changePassword(Request $request, NotificationService $notifications): JsonResponse
    {
        $request->validate([
            'current_password' => 'required|string|max:100',
            'password'         => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
        ]);

        $user = $request->user();

        try {
            $this->guard->confirm($user, $request->current_password, (string) $request->ip());
        } catch (LoginThrottledException $e) {
            return response()->json(['error' => 'Too many attempts. Try again later.', 'retry_after' => $e->retryAfter], 429)
                ->header('Retry-After', (string) $e->retryAfter);
        } catch (InvalidCredentialsException) {
            return response()->json(['error' => 'Your current PIN is incorrect.'], 403);
        }

        if (WeakSecret::isWeak($request->password)) {
            return response()->json(['error' => 'Choose a PIN that is harder to guess.'], 422);
        }

        if (Hash::check($request->password, $user->password)) {
            return response()->json(['error' => 'Choose a PIN different from your current one.'], 422);
        }

        $user->update(['password' => Hash::make($request->password)]);
        $this->sessions->revokeAll($user, $user->currentAccessToken()->id);

        try {
            $notifications->send($user, 'Your PIN was changed', 'If this was not you, contact support right away.', 'security');
        } catch (\Throwable $e) {
            Log::warning('[change-pin] notification failed: ' . $e->getMessage());
        }

        return response()->json(['message' => 'PIN changed. Other devices were signed out.']);
    }

    private function maskIp(?string $ip): ?string
    {
        if (! $ip) {
            return null;
        }

        if (str_contains($ip, ':')) {
            return implode(':', array_slice(explode(':', $ip), 0, 3)) . ':…';
        }

        $parts = explode('.', $ip);

        return count($parts) === 4 ? "{$parts[0]}.{$parts[1]}.{$parts[2]}.x" : $ip;
    }
}
