<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\FileUploadService;
use App\Services\TaskService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OnboardingController extends Controller
{
    // ─────────────────────────────────────────────
    // STEP 1: Name, email, referral code (referrer's)
    // ─────────────────────────────────────────────
    public function updateBasicInfo(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'name'          => 'required|string|min:2|max:100',
            'email'         => 'required|email|unique:users,email,' . $user->id,
            'avatar'        => 'nullable|file|max:10480|mimes:jpg,jpeg,png',
            'referral_code' => 'nullable|string|exists:users,referral_code',
        ]);

        $referredBy = null;

        if ($request->filled('referral_code')) {
            $referrer = User::query()->where('referral_code', $request->referral_code)
                ->where('id', '!=', $user->id)
                ->first();

            if (! $referrer) {
                return response()->json(['error' => 'Invalid referral code'], 400);
            }

            $referredBy = $referrer->id;
        }

        // if ($request->hasFile('avatar')) {
        //     $profileImageUrl = FileUploadService::uploadFile($request->file('avatar'));
        // }

        $user->update([
            'name'        => $request->name,
            'email'       => $request->email,
            'referred_by' => $referredBy,
            'avatar' => $profileImageUrl ?? null,
        ]);

        return response()->json(['message' => 'Basic info saved']);
    }

    // ─────────────────────────────────────────────
    // STEP 2: DOB, NIN, gender, address, state, LGA
    // ─────────────────────────────────────────────
    public function updateIdentification(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'dob'     => 'required|date|before:18 years ago',
            'nin'     => 'nullable|string|size:11|regex:/^\d{11}$/',
            'gender'  => ['required', Rule::in(['Male', 'Female', 'Non-Binary'])],
            'address' => 'required|string|max:255',
            'state'   => 'required|string|max:100',
            'lga'     => 'required|string|max:100',
        ]);

        $user->update([
            'dob'     => $request->dob,
            'nin'     => $request->nin,
            'gender'  => $request->gender,
            'address' => $request->address,
            'state'   => $request->state,
            'lga'     => $request->lga,
        ]);

        return response()->json(['message' => 'Identification info saved']);
    }

    // ─────────────────────────────────────────────
    // STEP 3: Login preference
    // ─────────────────────────────────────────────
    public function updateLoginPreference(Request $request)
    {
        $user = $request->user();

        $request->validate([
            'login_preference' => ['required', Rule::in(['remember_me', 'always_require', 'inactivity'])],
        ]);

        $settings = $user->settings ?? [];
        $settings['login_preference'] = $request->login_preference;

        $user->update(['settings' => $settings]);

        // Seed onboarding tasks now that profile is complete
        TaskService::seedOnboardingTasks($user);

        return response()->json([
            'message'          => 'Onboarding complete',
            'login_preference' => $request->login_preference,
        ]);
    }
}
