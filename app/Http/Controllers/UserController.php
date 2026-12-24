<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Services\FileUploadService;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Exceptions\InvalidCredentialsException;
use App\Models\User;
use App\Exceptions\LoginThrottledException;
use App\Exceptions\OtpUnavailableException;
use App\Services\LoginGuard;
use App\Services\OtpService;
use App\Services\SessionService;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class UserController extends Controller
{
    public function __construct(
        private OtpService $otp,
        private LoginGuard $guard,
        private SessionService $sessions,
    ) {}

    // ── Helpers ───────────────────────────────────────────────────────────────

    /**
     * Read a key from the user's settings jsonb column.
     */
    private function getSetting($user, string $key): mixed
    {
        $settings = is_array($user->settings)
            ? $user->settings
            : json_decode($user->settings ?? '{}', true);

        return $settings[$key] ?? null;
    }

    /**
     * Merge a key into the user's settings jsonb column.
     */
    private function setSetting($user, string $key, mixed $value): void
    {
        $settings = is_array($user->settings)
            ? $user->settings
            : json_decode($user->settings ?? '{}', true);

        $settings[$key] = $value;
        $user->settings = $settings;
        $user->save();
    }

    /**
     * Check whether a field is still within its 30-day cooldown.
     * Returns the number of days remaining (0 = can change now).
     */
    private function cooldownDaysRemaining($user, string $field): int
    {
        $lastChanged = $this->getSetting($user, "{$field}_last_changed");
        if (! $lastChanged) return 0;

        $daysPassed = now()->diffInDays(\Carbon\Carbon::parse($lastChanged));
        $remaining  = 30 - $daysPassed;

        return $remaining > 0 ? (int) ceil($remaining) : 0;
    }

    /**
     * Stamp the current time as the last-changed date for a field.
     */
    private function stampCooldown($user, string $field): void
    {
        $this->setSetting($user, "{$field}_last_changed", now()->toISOString());
    }

    public function updateProfileImage(Request $request)
    {
        $request->validate([
            'avatar' => 'required|file|max:10480|mimes:jpg,jpeg,png',
        ]);

        $user = $request->user();

        try {
            // Upload the new avatar
            $profileImageUrl = FileUploadService::uploadFile($request->file('avatar'));

            if (!$profileImageUrl) {
                return response()->json(['error' => 'Failed to upload avatar.'], 500);
            }

            // Delete the old avatar if it exists
            if ($user->avatar) {
                FileUploadService::delete($user->avatar);
            }

            // Update the user's avatar URL
            $user->avatar = $profileImageUrl;
            $user->save();

            return response()->json([
                'message' => 'Profile image updated successfully.',
                'avatar'  => $user->avatar,
            ]);
        } catch (\Throwable $e) {
            return response()->json(['error' => 'An error occurred while updating the profile image.', 'details' => $e->getMessage()], 500);
        }
    }

    // ── Update name ───────────────────────────────────────────────────────────

    public function updateName(Request $request)
    {
        $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:200', 'regex:/^[A-Za-z\s]+$/'],
        ]);

        $user = $request->user();

        $remaining = $this->cooldownDaysRemaining($user, 'name');
        if ($remaining > 0) {
            return response()->json([
                'error'          => 'You can only change your name once every 30 days.',
                'days_remaining' => $remaining,
            ], 429);
        }

        $user->name = trim($request->name);
        $user->save();

        $this->stampCooldown($user, 'name');

        return response()->json([
            'message'          => 'Name updated successfully.',
            'name'             => $user->name,
            'name_last_changed' => $this->getSetting($user, 'name_last_changed'),
        ]);
    }

    // ── Update address ────────────────────────────────────────────────────────

    public function updateAddress(Request $request)
    {
        $request->validate([
            'address' => 'required|string|min:5|max:255',
            'state'   => 'nullable|string|max:100',
            'lga'     => 'nullable|string|max:100',
        ]);

        $user = $request->user();

        $remaining = $this->cooldownDaysRemaining($user, 'address');
        if ($remaining > 0) {
            return response()->json([
                'error'          => 'You can only change your address once every 30 days.',
                'days_remaining' => $remaining,
            ], 429);
        }

        $user->address = trim($request->address);
        if ($request->filled('state')) $user->state = trim($request->state);
        if ($request->filled('lga'))   $user->lga   = trim($request->lga);
        $user->save();

        $this->stampCooldown($user, 'address');

        return response()->json([
            'message'              => 'Address updated successfully.',
            'address'              => trim("{$user->address}, {$user->lga}, {$user->state}", ', '),
            'address_last_changed' => $this->getSetting($user, 'address_last_changed'),
        ]);
    }

    // ── Changing the email or phone on an account ─────────────────────────
    // These are the keys to the account (a PIN reset goes to the phone on file),
    // so a login token alone is not enough: the PIN is confirmed first, and
    // counted like a login so it cannot be guessed here either.

    private function confirmPin(Request $request): ?JsonResponse
    {
        try {
            $this->guard->confirm($request->user(), $request->input('password'), (string) $request->ip());
        } catch (LoginThrottledException $e) {
            return response()->json(['error' => 'Too many attempts. Try again later.', 'retry_after' => $e->retryAfter], 429)
                ->header('Retry-After', (string) $e->retryAfter);
        } catch (InvalidCredentialsException) {
            return response()->json(['error' => 'Your PIN is incorrect.'], 403);
        }

        return null;
    }

    private function otpUnavailable(): JsonResponse
    {
        return response()->json(['error' => 'We could not send or check the code right now. Please try again shortly.'], 503);
    }

    /** Sign out every other device after a change to the account's keys. */
    private function afterKeyChange(Request $request): void
    {
        $this->sessions->revokeAll($request->user(), $request->user()->currentAccessToken()->id);
    }

    public function sendEmailOtp(Request $request)
    {
        $request->validate([
            'email'    => 'required|email|unique:users,email',
            'password' => 'required|string|max:100',
        ]);

        if ($denied = $this->confirmPin($request)) {
            return $denied;
        }

        $remaining = $this->cooldownDaysRemaining($request->user(), 'email');
        if ($remaining > 0) {
            return response()->json([
                'error'          => 'You can only change your email once every 30 days.',
                'days_remaining' => $remaining,
            ], 429);
        }

        try {
            $this->otp->send($request->email, 'email');
        } catch (OtpUnavailableException) {
            return $this->otpUnavailable();
        }

        return response()->json(['message' => 'Verification code sent to email.']);
    }

    public function verifyEmailOtp(Request $request)
    {
        $request->validate([
            'email'    => 'required|email|unique:users,email',
            'code'     => 'required|string|max:10',
            'password' => 'required|string|max:100',
        ]);

        if ($denied = $this->confirmPin($request)) {
            return $denied;
        }

        $user = $request->user();

        try {
            if (! $this->otp->check($request->email, $request->code)) {
                return response()->json(['error' => 'Invalid or expired code.'], 400);
            }
        } catch (OtpUnavailableException) {
            return $this->otpUnavailable();
        }

        $user->email             = $request->email;
        $user->email_verified_at = now();
        $user->save();

        $this->stampCooldown($user, 'email');
        $this->afterKeyChange($request);

        return response()->json([
            'message'            => 'Email updated successfully.',
            'email'              => $user->email,
            'email_last_changed' => $this->getSetting($user, 'email_last_changed'),
        ]);
    }

    public function sendPhoneOtp(Request $request)
    {
        $request->validate([
            'phone'    => 'required|string|max:25',
            'password' => 'required|string|max:100',
        ]);

        if ($denied = $this->confirmPin($request)) {
            return $denied;
        }

        $phone = Phone::normalize($request->phone);
        if (! $phone || $this->phoneTaken($phone, $request->user()->id)) {
            return response()->json(['error' => 'This phone number cannot be used.'], 422);
        }

        $remaining = $this->cooldownDaysRemaining($request->user(), 'phone');
        if ($remaining > 0) {
            return response()->json([
                'error'          => 'You can only change your phone once every 30 days.',
                'days_remaining' => $remaining,
            ], 429);
        }

        try {
            $this->otp->send($phone, 'sms');
        } catch (OtpUnavailableException) {
            return $this->otpUnavailable();
        }

        return response()->json(['message' => 'OTP sent to phone.']);
    }

    public function verifyPhoneOtp(Request $request)
    {
        $request->validate([
            'phone'    => 'required|string|max:25',
            'code'     => 'required|string|max:10',
            'password' => 'required|string|max:100',
        ]);

        if ($denied = $this->confirmPin($request)) {
            return $denied;
        }

        $phone = Phone::normalize($request->phone);
        if (! $phone || $this->phoneTaken($phone, $request->user()->id)) {
            return response()->json(['error' => 'This phone number cannot be used.'], 422);
        }

        $user = $request->user();

        try {
            if (! $this->otp->check($phone, $request->code)) {
                return response()->json(['error' => 'Invalid or expired OTP.'], 400);
            }
        } catch (OtpUnavailableException) {
            return $this->otpUnavailable();
        }

        $user->phone             = $phone;
        $user->phone_verified_at = now();
        $user->save();

        $this->stampCooldown($user, 'phone');
        $this->afterKeyChange($request);

        return response()->json([
            'message'            => 'Phone updated successfully.',
            'phone'              => $user->phone,
            'phone_last_changed' => $this->getSetting($user, 'phone_last_changed'),
        ]);
    }

    private function phoneTaken(string $e164, int $exceptUserId): bool
    {
        return User::query()->whereIn('phone', Phone::variants($e164))->where('id', '!=', $exceptUserId)->exists();
    }


    public function updateSettings(Request $request)
    {
        $request->validate([
            // Accept any flat key-value object. We don't whitelist specific keys
            // here because 'settings' is a general-purpose bag used for things
            // like login_preference, showBalance, pref_airtime, pref_data, etc.
            // and new settings get added over time without backend changes.
            'settings' => ['required', 'array'],
        ]);

        $user = $request->user();

        // Merge rather than replace — this.setSetting() already does single-key
        // merges, but since the frontend may send several keys in one request
        // (e.g. { showBalance: true, pref_airtime: 'mtn' }), we merge the whole
        // incoming array against the existing settings in one save.
        $existing = is_array($user->settings)
            ? $user->settings
            : json_decode($user->settings ?? '{}', true);

        $merged = array_merge($existing, $request->settings);

        $user->settings = $merged;
        $user->save();

        return response()->json([
            'message'  => 'Settings updated successfully.',
            'settings' => $user->settings,
        ]);
    }
}
