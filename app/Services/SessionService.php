<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SessionService
{
    /** Create a login token that expires, and the session row the user sees in "devices". Returns the token. */
    public function start(User $user, Request $request): string
    {
        $token = $user->createToken('auth', ['*'], now()->addDays((int) config('security.token_days')));

        DB::table('user_sessions')->insert([
            'user_id'        => $user->id,
            'token_id'       => $token->accessToken->id,
            'device_name'    => mb_substr((string) $request->input('device_name', 'Unknown Device'), 0, 100),
            'platform'       => $request->input('platform', 'unknown'),
            'ip_address'     => $request->ip(),
            'last_active_at' => now(),
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        return $token->plainTextToken;
    }

    /** Sign the user out everywhere (optionally keeping one device). The session rows go with their tokens. */
    public function revokeAll(User $user, ?int $exceptTokenId = null): int
    {
        $tokens = $user->tokens();

        if ($exceptTokenId !== null) {
            $tokens->where('id', '!=', $exceptTokenId);
        }

        return $tokens->delete();
    }
}
