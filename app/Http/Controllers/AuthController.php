<?php

namespace App\Http\Controllers;

use App\Exceptions\OtpUnavailableException;
use App\Models\User;
use App\Services\LoginGuard;
use App\Services\NotificationService;
use App\Services\OtpService;
use App\Services\SessionService;
use App\Support\Phone;
use App\Support\WeakSecret;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    private const PIN_RULES = ['required', 'string', 'size:6', 'regex:/^\d{6}$/'];

    public function __construct(
        private OtpService $otp,
        private LoginGuard $guard,
        private SessionService $sessions,
    ) {}

    // ── Signup, step 1: send a code ───────────────────────────────────────
    public function sendPhoneOtp(Request $request): JsonResponse
    {
        $request->validate(['phone' => 'required|string|max:25']);

        $phone = Phone::normalize($request->phone);
        if (! $phone) {
            return $this->invalidPhone();
        }

        // The answer is the same whether or not the number is already registered, so this
        // endpoint cannot be used to find out who has an account. A registered number
        // simply gets no code.
        if (! $this->userFor($phone)) {
            try {
                $this->otp->send($phone, 'sms');
            } catch (OtpUnavailableException) {
                return response()->json(['error' => 'We could not send a code right now. Please try again shortly.'], 503);
            }
        }

        return response()->json(['message' => 'If this number can be registered, a code is on its way.']);
    }

    // ── Signup, step 2: check the code ────────────────────────────────────
    public function verifyPhoneOtp(Request $request): JsonResponse
    {
        $request->validate([
            'phone' => 'required|string|max:25',
            'code'  => 'required|string|max:10',
        ]);

        $phone = Phone::normalize($request->phone);
        if (! $phone) {
            return $this->invalidPhone();
        }

        // A registered number never had a code sent, and gets the same answer as a wrong code.
        if ($this->userFor($phone)) {
            return $this->invalidCode();
        }

        try {
            if (! $this->otp->check($phone, $request->code)) {
                return $this->invalidCode();
            }
        } catch (OtpUnavailableException) {
            return response()->json(['error' => 'We could not check the code right now. Please try again shortly.'], 503);
        }

        // Hand the person who just proved they own this number a secret only they hold.
        // complete-signup needs it, so knowing the phone number is no longer enough.
        $token = Str::random(64);

        DB::table('phone_verifications')->updateOrInsert(
            ['phone' => $phone],
            [
                'verified'          => true,
                'consumed'          => false,
                'signup_token_hash' => hash('sha256', $token),
                'verified_at'       => now(),
                'expires_at'        => now()->addMinutes((int) config('security.signup_token_minutes')),
                'consumed_at'       => null,
                'updated_at'        => now(),
                'created_at'        => now(),
            ]
        );

        return response()->json(['message' => 'Phone verified.', 'signup_token' => $token]);
    }

    // ── Signup, step 3: choose a PIN and create the account ───────────────
    public function completeSignup(Request $request): JsonResponse
    {
        $request->validate([
            'phone'        => 'required|string|max:25',
            'signup_token' => 'required|string|size:64',
            'password'     => self::PIN_RULES,
            'device_name'  => 'nullable|string|max:100',
            'platform'     => 'nullable|string|in:ios,android',
        ]);

        $phone = Phone::normalize($request->phone);
        if (! $phone) {
            return $this->invalidPhone();
        }

        if (WeakSecret::isWeak($request->password)) {
            return response()->json(['error' => 'Choose a PIN that is harder to guess.'], 422);
        }

        try {
            $user = DB::transaction(function () use ($request, $phone) {
                $row = DB::table('phone_verifications')
                    ->where('phone', $phone)
                    ->where('verified', true)
                    ->where('consumed', false)
                    ->where('expires_at', '>', now())
                    ->lockForUpdate()
                    ->first();

                if (! $row || ! hash_equals((string) $row->signup_token_hash, hash('sha256', $request->signup_token))) {
                    return null;
                }

                if ($this->userFor($phone)) {
                    return null;
                }

                $user = User::create([
                    'phone'             => $phone,
                    'password'          => Hash::make($request->password),
                    'referral_code'     => strtoupper(Str::random(8)),
                    'phone_verified_at' => now(),
                ]);

                DB::table('phone_verifications')
                    ->where('phone', $phone)
                    ->update(['consumed' => true, 'consumed_at' => now(), 'signup_token_hash' => null]);

                return $user;
            });
        } catch (\Throwable $e) {
            Log::error('[signup] failed: ' . $e->getMessage());

            return response()->json(['error' => 'Signup failed. Please try again.'], 500);
        }

        if (! $user) {
            return response()->json(['error' => 'Phone verification expired. Please verify your number again.'], 400);
        }

        try {
            $token = $this->sessions->start($user, $request);
        } catch (\Throwable $e) {
            // The account exists; only the first sign-in failed. Say so rather than leave them guessing.
            Log::error('[signup] account created but could not start a session: ' . $e->getMessage());

            return response()->json(['error' => 'Your account was created, but we could not sign you in. Please sign in with your PIN.'], 500);
        }

        return response()->json(['token' => $token], 201);
    }

    // ── Login ─────────────────────────────────────────────────────────────
    public function login(Request $request): JsonResponse
    {
        $request->validate([
            'phone'       => 'required|string|max:25',
            'password'    => 'required|string|max:100',
            'device_name' => 'nullable|string|max:100',
            'platform'    => 'nullable|string|in:ios,android',
        ]);

        $ip = (string) $request->ip();

        // Count the attempt first, atomically, and stop here if it is over the limit: a locked
        // account never even looks at the PIN, so it cannot be guessed at, and a burst of
        // simultaneous guesses cannot slip past a check-then-count race.
        if (($wait = $this->guard->reserve($request->phone, $ip)) > 0) {
            return $this->throttled($wait);
        }

        $phone = Phone::normalize($request->phone);
        $user = $phone ? $this->userFor($phone) : null;

        if (! $user) {
            $this->guard->burn($request->password); // same work as a real check
        }

        if (! $user || ! Hash::check($request->password, $user->password)) {
            $this->guard->fail($request->phone, $ip);

            return response()->json(['error' => 'Invalid credentials'], 401);
        }

        $this->guard->succeed($request->phone, $ip);

        // Accounts created before numbers were normalised are tidied up as they log in.
        if ($user->phone !== $phone && ! User::where('phone', $phone)->where('id', '!=', $user->id)->exists()) {
            $user->update(['phone' => $phone]);
        }

        return response()->json([
            'token'            => $this->sessions->start($user, $request),
            'login_preference' => $user->login_preference,
            'user'             => [
                'id'     => $user->id,
                'phone'  => $user->phone,
                'name'   => $user->settings['name'] ?? null,
                'avatar' => $user->settings['avatar'] ?? null,
            ],
        ]);
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete(); // the session row cascades

        return response()->json(['message' => 'Signed out.']);
    }

    // ── Forgot PIN ────────────────────────────────────────────────────────
    public function sendPasswordResetOtp(Request $request): JsonResponse
    {
        $request->validate(['phone' => 'required|string|max:25']);

        $phone = Phone::normalize($request->phone);
        if (! $phone) {
            return $this->invalidPhone();
        }

        // Same answer for known and unknown numbers.
        if ($this->userFor($phone)) {
            try {
                $this->otp->send($phone, 'sms');
            } catch (OtpUnavailableException) {
                return response()->json(['error' => 'We could not send a code right now. Please try again shortly.'], 503);
            }
        }

        return response()->json(['message' => 'If an account exists for this number, a code is on its way.']);
    }

    public function resetPassword(Request $request, NotificationService $notifications): JsonResponse
    {
        $request->validate([
            'phone'    => 'required|string|max:25',
            'code'     => 'required|string|max:10',
            'password' => self::PIN_RULES,
        ]);

        $phone = Phone::normalize($request->phone);
        if (! $phone) {
            return $this->invalidPhone();
        }

        if (WeakSecret::isWeak($request->password)) {
            return response()->json(['error' => 'Choose a PIN that is harder to guess.'], 422);
        }

        $user = $this->userFor($phone);

        try {
            // No code was ever sent to an unknown number, so that case is the same as a wrong code.
            if (! $user || ! $this->otp->check($phone, $request->code)) {
                return $this->invalidCode();
            }
        } catch (OtpUnavailableException) {
            return response()->json(['error' => 'We could not check the code right now. Please try again shortly.'], 503);
        }

        $user->update(['password' => Hash::make($request->password)]);

        // Whoever had the old PIN (or a stolen login) is signed out everywhere.
        $this->sessions->revokeAll($user);
        $this->guard->reset($phone);

        try {
            $notifications->send($user, 'Your PIN was changed', 'If this was not you, contact support right away.', 'security');
        } catch (\Throwable $e) {
            Log::warning('[reset-pin] notification failed: ' . $e->getMessage());
        }

        return response()->json(['message' => 'PIN changed. Please sign in again.']);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'user' => [
                'id'            => $user->id,
                'phone'          => $user->phone,
                'name'            => $user->name ?? null,
                'email'           => $user->email ?? null,
                'balance'         => $user->balance ?? 0,
                'points'          => $user->points ?? 0,
                'avatar'          => $user->avatar ?? null,
                'level'            => $user->level ?? null,
                'referral_code'   => $user->referral_code ?? null,
                'gender'           => $user->gender ?? null,
                'dob'              => $user->dob ?? null,
                'address'          => $user->address ?? null,
                'state'            => $user->state ?? null,
                'lga'              => $user->lga ?? null,
                'settings'          => $user->settings,
            ],
        ]);
    }

    // ── helpers ───────────────────────────────────────────────────────────

    /** The account for a canonical number, whichever way it was originally stored. */
    private function userFor(string $e164): ?User
    {
        return User::query()->whereIn('phone', Phone::variants($e164))->first();
    }

    private function throttled(int $seconds): JsonResponse
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return response()
            ->json(['error' => "Too many attempts. Try again in {$minutes} " . Str::plural('minute', $minutes) . '.', 'retry_after' => $seconds], 429)
            ->header('Retry-After', (string) $seconds);
    }

    private function invalidPhone(): JsonResponse
    {
        return response()->json(['error' => 'Enter a valid Nigerian mobile number.'], 422);
    }

    private function invalidCode(): JsonResponse
    {
        return response()->json(['error' => 'Invalid or expired code.'], 400);
    }
}
