<?php

namespace App\Http\Controllers;

use App\Models\Transaction;
use App\Services\FileUploadService;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Twilio\Http\CurlClient;
use Twilio\Rest\Client as TwilioClient;
use Illuminate\Support\Str;

class UserController extends Controller
{
    protected TwilioClient $twilio;

    public function __construct()
    {
        $this->twilio = new TwilioClient(
            config('services.twilio.sid'),
            config('services.twilio.token')
        );

        $this->twilio->setHttpClient(
            new CurlClient([
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_CONNECTTIMEOUT => 10,
            ])
        );
    }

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

    // ── Send email OTP ────────────────────────────────────────────────────────

    public function sendEmailOtp(Request $request)
    {
        $request->validate([
            'email' => 'required|email|unique:users,email',
        ]);

        $user = $request->user();

        $remaining = $this->cooldownDaysRemaining($user, 'email');
        if ($remaining > 0) {
            return response()->json([
                'error'          => 'You can only change your email once every 30 days.',
                'days_remaining' => $remaining,
            ], 429);
        }

        try {
            $this->twilio->verify->v2
                ->services(config('services.twilio.verify_sid'))
                ->verifications
                ->create($request->email, 'email');
        } catch (\Exception $e) {
            return response()->json([
                'error'  => 'Failed to send verification code.',
                'detail' => $e->getMessage(),
            ], 500);
        }

        return response()->json(['message' => 'Verification code sent to email.']);
    }

    // ── Verify email OTP + save ───────────────────────────────────────────────

    public function verifyEmailOtp(Request $request)
    {
        $request->validate([
            'email' => 'required|email|unique:users,email',
            'code'  => 'required|string',
        ]);

        $user = $request->user();

        try {
            $check = $this->twilio->verify->v2
                ->services(config('services.twilio.verify_sid'))
                ->verificationChecks
                ->create([
                    'to'   => $request->email,
                    'code' => $request->code,
                ]);
        } catch (\Exception $e) {
            return response()->json([
                'error'  => 'Verification check failed.',
                'detail' => $e->getMessage(),
            ], 500);
        }

        if ($check->status !== 'approved') {
            return response()->json(['error' => 'Invalid or expired code.'], 400);
        }

        $user->email             = $request->email;
        $user->email_verified_at = now();
        $user->save();

        $this->stampCooldown($user, 'email');

        return response()->json([
            'message'            => 'Email updated successfully.',
            'email'              => $user->email,
            'email_last_changed' => $this->getSetting($user, 'email_last_changed'),
        ]);
    }

    // ── Send phone OTP ────────────────────────────────────────────────────────

    public function sendPhoneOtp(Request $request)
    {
        $request->validate([
            'phone' => 'required|string|unique:users,phone',
        ]);

        $user = $request->user();

        $remaining = $this->cooldownDaysRemaining($user, 'phone');
        if ($remaining > 0) {
            return response()->json([
                'error'          => 'You can only change your phone once every 30 days.',
                'days_remaining' => $remaining,
            ], 429);
        }

        try {
            $this->twilio->verify->v2
                ->services(config('services.twilio.verify_sid'))
                ->verifications
                ->create($request->phone, 'sms');
        } catch (\Exception $e) {
            return response()->json([
                'error'  => 'Failed to send OTP.',
                'detail' => $e->getMessage(),
            ], 500);
        }

        return response()->json(['message' => 'OTP sent to phone.']);
    }

    // ── Verify phone OTP + save ───────────────────────────────────────────────

    public function verifyPhoneOtp(Request $request)
    {
        $request->validate([
            'phone' => 'required|string|unique:users,phone',
            'code'  => 'required|string',
        ]);

        $user = $request->user();

        try {
            $check = $this->twilio->verify->v2
                ->services(config('services.twilio.verify_sid'))
                ->verificationChecks
                ->create([
                    'to'   => $request->phone,
                    'code' => $request->code,
                ]);
        } catch (\Exception $e) {
            return response()->json([
                'error'  => 'Verification check failed.',
                'detail' => $e->getMessage(),
            ], 500);
        }

        if ($check->status !== 'approved') {
            return response()->json(['error' => 'Invalid or expired OTP.'], 400);
        }

        $user->phone             = $request->phone;
        $user->phone_verified_at = now();
        $user->save();

        $this->stampCooldown($user, 'phone');

        return response()->json([
            'message'            => 'Phone updated successfully.',
            'phone'              => $user->phone,
            'phone_last_changed' => $this->getSetting($user, 'phone_last_changed'),
        ]);
    }


    // ── Update points (earn or redeem) ──────────────────────────────────────────

    public function updatePoints(Request $request)
    {
        $request->validate([
            'points' => ['required', 'integer', 'not_in:0'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $user = $request->user();

        DB::transaction(function () use ($request, $user) {
            $freshUser = $user->newQuery()->lockForUpdate()->find($user->id);

            $newPoints = $freshUser->points + $request->points;

            if ($newPoints < 0) {
                abort(422, 'Insufficient points for this operation.');
            }

            $freshUser->points = $newPoints;
            $freshUser->save();

            $user->points = $newPoints;
        });

        return response()->json([
            'message' => $request->points > 0
                ? 'Points credited successfully.'
                : 'Points redeemed successfully.',
            'points'  => $user->points,
        ]);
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
