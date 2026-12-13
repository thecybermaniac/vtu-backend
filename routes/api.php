<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\PaystackController;
use App\Http\Controllers\PaystackWebhookController;
use App\Http\Controllers\VtuWebhookController;
use App\Http\Controllers\ServicesController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\UserCardController;
use App\Http\Controllers\UserController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/auth/send-phone-otp',   [AuthController::class, 'sendPhoneOtp']);
Route::post('/auth/verify-phone-otp', [AuthController::class, 'verifyPhoneOtp']);
Route::post('/auth/complete-signup',  [AuthController::class, 'completeSignup']);
Route::post('/auth/login',            [AuthController::class, 'login']);

Route::middleware('auth:sanctum')->get('/auth/me', [AuthController::class, 'me']);

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/user/session', fn(Request $request) => response()->json([
        'valid' => true,
        'user'  => $request->user(),
    ]));

    Route::post('/onboarding/basic-info', [OnboardingController::class, 'updateBasicInfo']);
    Route::post('/onboarding/identification', [OnboardingController::class, 'updateIdentification']);
    Route::post('/onboarding/login-preference', [OnboardingController::class, 'updateLoginPreference']);
    Route::get('/tasks', [TaskController::class, 'index']);
    Route::post('/tasks/{id}/complete', [TaskController::class, 'complete']);
    Route::get('/transactions', [TransactionController::class, 'index']);

    // single-stage
    Route::post('user/avatar',  [UserController::class, 'updateProfileImage']);
    Route::patch('user/name',    [UserController::class, 'updateName']);
    Route::patch('user/address', [UserController::class, 'updateAddress']);

    // two-stage: email
    Route::post('user/email/send-otp',   [UserController::class, 'sendEmailOtp']);
    Route::post('user/email/verify-otp', [UserController::class, 'verifyEmailOtp']);

    // two-stage: phone
    Route::post('user/phone/send-otp',   [UserController::class, 'sendPhoneOtp']);
    Route::post('user/phone/verify-otp', [UserController::class, 'verifyPhoneOtp']);


    Route::patch('user/settings', [UserController::class, 'updateSettings']);

    Route::get('notifications',           [NotificationController::class, 'index']);
    Route::patch('notifications/read-all',  [NotificationController::class, 'markAllRead']);
    Route::patch('notifications/{id}/read', [NotificationController::class, 'markRead']);

    // ── Push tokens ──────────────────────────────────────────────────────────

    Route::post('push-token', [NotificationController::class, 'storePushToken']);
    Route::delete('push-token', [NotificationController::class, 'deletePushToken']);

    Route::prefix('cards')->group(function () {
        Route::get('/list', [UserCardController::class, 'index']);
        Route::post('/store', [UserCardController::class, 'store']);
        Route::delete('/delete/{id}', [UserCardController::class, 'destroy']);
    });


    Route::prefix('paystack')->group(function () {
        Route::post('/initialize', [PaystackController::class, 'initialize']);
        Route::post('/verify', [PaystackController::class, 'verify']);
        Route::post('/charge', [PaystackController::class, 'chargeCard']);
    });

    Route::get('products', [ProductController::class, 'index']);
    Route::get('purchases/{reference}', [PurchaseController::class, 'show']);

    Route::prefix('services')->group(function () {
        Route::post('/airtime', [ServicesController::class, 'airtime']);
        Route::post('/data', [ServicesController::class, 'data']);
        Route::post('/betting', [ServicesController::class, 'betting']);
        Route::post('/electricity', [ServicesController::class, 'electricity']);
        Route::post('/tv', [ServicesController::class, 'tv']);
        Route::post('/verify-customer', [ServicesController::class, 'verifyCustomer']);
    });
});

// Paystack calls this itself, so it has no user token. The HMAC signature is
// the authentication.
Route::post('webhooks/paystack', [PaystackWebhookController::class, 'handle']);

// vtu.ng calls this when a purchase changes state. Authenticated by its HMAC signature.
Route::post('webhooks/vtu', [VtuWebhookController::class, 'handle']);
