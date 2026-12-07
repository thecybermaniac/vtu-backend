<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PaystackController extends Controller
{
    private string $secretKey;
    private string $baseUrl = 'https://api.paystack.co';

    public function __construct()
    {
        $this->secretKey = config('services.paystack.secret');
    }

    /**
     * POST /api/paystack/initialize
     */
    public function initialize(Request $request): JsonResponse
    {
        try {
            $user = $request->user();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated',
                ], 401);
            }

            $email = $user->email;
            $userId = $user->id;
            $amount = $request->input('amount');
            $mode = $request->input('mode', 'deposit');

            $amountInKobo = (int) round((float) $amount * 100);

            $body = [
                'email' => $email,
                'amount' => $amountInKobo,
                'callback_url' => 'vtuapp://paystack/callback',
                'metadata' => [
                    'userId' => $userId,
                    'mode' => $mode,
                ],
            ];

            // Card linking: restrict to card channel only
            if ($mode === 'card_link') {
                $body['channels'] = ['card'];
            }

            $response = Http::withToken($this->secretKey)
                ->post("{$this->baseUrl}/transaction/initialize", $body);

            $data = $response->json();

            if ($response->failed() || empty($data['status'])) {
                throw new \RuntimeException(
                    $data['message'] ?? 'Failed to initialize transaction'
                );
            }

            return response()->json([
                'success' => true,
                'authorization_url' => $data['data']['authorization_url'] ?? null,
                'reference' => $data['data']['reference'] ?? null,
            ]);
        } catch (\Throwable $e) {
            Log::error('[initialize] Error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/paystack/verify
     */
    public function verify(Request $request): JsonResponse
    {
        try {
            $reference = $request->input('reference');

            if (!$reference) {
                throw new \InvalidArgumentException('Reference is required');
            }

            $response = Http::withToken($this->secretKey)
                ->get("{$this->baseUrl}/transaction/verify/{$reference}");

            $data = $response->json();

            if (empty($data['status']) || ($data['data']['status'] ?? null) !== 'success') {
                throw new \RuntimeException(
                    $data['message'] ?? 'Transaction verification failed'
                );
            }

            // Return amount in Naira (Paystack stores in kobo)
            $amountInNaira = $data['data']['amount'] / 100;

            return response()->json([
                'success' => true,
                'transaction' => [
                    'reference' => $data['data']['reference'],
                    'amount' => $amountInNaira,
                    'status' => $data['data']['status'],
                    'paidAt' => $data['data']['paid_at'] ?? null,
                    'channel' => $data['data']['channel'] ?? null,
                    'currency' => $data['data']['currency'] ?? null,
                ],
                // Included for card_link mode — null for non-card channels
                'authorization' => $data['data']['authorization'] ?? null,
                'customerEmail' => $data['data']['customer']['email'] ?? null,
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        } catch (\Throwable $e) {
            Log::error('[verify] Error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * POST /api/paystack/charge
     * Charges a previously saved card authorization — no WebView needed.
     */
    public function chargeCard(Request $request): JsonResponse
    {
        try {
            $user = $request->user();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthenticated',
                ], 401);
            }

            $email = $user->email;
            $authorizationCode = $request->input('authorization_code');
            $amount = $request->input('amount');

            if (!$authorizationCode || !$amount) {
                throw new \InvalidArgumentException(
                    'authorization_code and amount are required'
                );
            }

            $amountInKobo = (int) round((float) $amount * 100);

            $response = Http::withToken($this->secretKey)
                ->post("{$this->baseUrl}/transaction/charge_authorization", [
                    'authorization_code' => $authorizationCode,
                    'email' => $email,
                    'amount' => $amountInKobo,
                    'currency' => 'NGN',
                ]);

            $data = $response->json();

            // Paystack may return paused=true when the card needs 2FA/OTP challenge.
            // Surface the authorization_url so the caller can open a WebView.
            if (!empty($data['data']['paused'])) {
                return response()->json([
                    'success' => false,
                    'requires_action' => true,
                    'authorization_url' => $data['data']['authorization_url'] ?? null,
                    'reference' => $data['data']['reference'] ?? null,
                    'message' => 'Card requires additional verification',
                ]);
            }

            if (empty($data['status']) || ($data['data']['status'] ?? null) !== 'success') {
                throw new \RuntimeException(
                    $data['data']['gateway_response']
                        ?? $data['message']
                        ?? 'Charge failed'
                );
            }

            $amountInNaira = $data['data']['amount'] / 100;

            return response()->json([
                'success' => true,
                'transaction' => [
                    'reference' => $data['data']['reference'],
                    'amount' => $amountInNaira,
                    'status' => $data['data']['status'],
                    'paidAt' => $data['data']['transaction_date'] ?? null,
                    'channel' => $data['data']['channel'] ?? null,
                    'currency' => $data['data']['currency'] ?? null,
                ],
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 400);
        } catch (\Throwable $e) {
            Log::error('[charge] Error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => $e->getMessage(),
            ], 500);
        }
    }
}