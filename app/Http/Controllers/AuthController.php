<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    // ─────────────────────────────────────────────
    // STEP 1: Mock phone OTP sending
    // ─────────────────────────────────────────────
    public function sendPhoneOtp(Request $request)
    {
        $request->validate([
            'phone' => 'required|string|unique:users,phone',
        ]);

        // Mock OTP sending - no actual SMS is sent
        return response()->json([
            'message' => 'Phone OTP sent (mock)',
        ]);
    }

    // ─────────────────────────────────────────────
    // STEP 2: Mock phone OTP verification
    // ─────────────────────────────────────────────
    public function verifyPhoneOtp(Request $request)
    {
        $request->validate([
            'phone' => 'required|string',
            'code'  => 'required|string',
        ]);

        // Mock verification - accept any code
        DB::table('phone_verifications')->updateOrInsert(
            ['phone' => $request->phone],
            [
                'verified'    => true,
                'consumed'    => false,
                'verified_at' => now(),
                'consumed_at' => null,
                'updated_at'  => now(),
                'created_at'  => now(),
            ]
        );

        return response()->json([
            'message' => 'Phone verified (mock)',
        ]);
    }

    // ─────────────────────────────────────────────
    // STEP 3: Complete signup (PIN only)
    // ─────────────────────────────────────────────
    public function completeSignup(Request $request)
    {
        $request->validate([
            'phone'       => 'required|string',
            'password'    => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
            'device_name' => 'nullable|string|max:100',
            'platform'    => 'nullable|string|in:ios,android',
        ]);

        try {
            DB::beginTransaction();

            $phoneVerif = DB::table('phone_verifications')
                ->where('phone', $request->phone)
                ->where('verified', true)
                ->where('consumed', false)
                ->lockForUpdate()
                ->first();

            if (! $phoneVerif) {
                DB::rollBack();
                return response()->json(['error' => 'Phone not verified or already used'], 400);
            }

            if (User::query()->where('phone', $request->phone)->exists()) {
                DB::rollBack();
                return response()->json(['error' => 'Phone already registered'], 400);
            }

            $user = User::create([
                'phone'             => $request->phone,
                'password'          => Hash::make($request->password),
                'referral_code'     => strtoupper(Str::random(8)),
                'phone_verified_at'  => now(),
            ]);

            DB::table('phone_verifications')
                ->where('phone', $request->phone)
                ->update(['consumed' => true, 'consumed_at' => now()]);

            DB::commit();

            // Now outside the transaction:
            $token = $user->createToken('auth');

            DB::table('user_sessions')->insert([
                'user_id'        => $user->id,
                'token_id'       => $token->accessToken->id,
                'device_name'    => $request->input('device_name', 'Unknown Device'),
                'platform'       => $request->input('platform', 'unknown'),
                'ip_address'     => $request->ip(),
                'last_active_at' => now(),
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);

            return response()->json([
                'token' => $token->plainTextToken,
            ], 201);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'error'  => 'Signup failed',
                'detail' => $e->getMessage(),
            ], 500);
        }
    }

    // ─────────────────────────────────────────────
    // LOGIN
    // ─────────────────────────────────────────────
    public function login(Request $request)
    {
        $request->validate([
            'phone'       => 'required|string',
            'password'    => 'required|string',
            'device_name' => 'nullable|string|max:100',
            'platform'    => 'nullable|string|in:ios,android',
        ]);

    $user = User::query()->where('phone', $request->phone)->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            return response()->json(['error' => 'Invalid credentials'], 401);
        }

        $token = $user->createToken('auth');

        DB::table('user_sessions')->insert([
            'user_id'        => $user->id,
            'token_id'       => $token->accessToken->id,
            'device_name'    => $request->input('device_name', 'Unknown Device'),
            'platform'       => $request->input('platform', 'unknown'),
            'ip_address'     => $request->ip(),
            'last_active_at' => now(),
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        return response()->json([
            'token'            => $token->plainTextToken,
            'login_preference' => $user->login_preference,
            'user'             => [
                'id'     => $user->id,
                'phone'  => $user->phone,
                'name'   => $user->settings['name'] ?? null,
                'avatar' => $user->settings['avatar'] ?? null,
            ],
        ]);
    }

    public function me(Request $request)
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
}
