<?php

namespace App\Http\Controllers;

use App\Models\UserCard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class UserCardController extends Controller
{
    /**
     * List all saved card for a user.
     */
    public function index(Request $request): JsonResponse
    {
        $cards = $request->user()
            ->cards()
            ->orderByDesc('is_default')
            ->latest()
            ->get();

        return response()->json([
            'success' => true,
            'cards' => $cards,
        ]);
    }

    /**
     * Save a new card authorization for a user.
     * POST /api/cards
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'authorization_code' => ['required', 'string'],
            'bank' => ['nullable', 'string'],
            'card_type' => ['nullable', 'string'],
            'brand' => ['nullable', 'string'],
            'last4' => ['required', 'string', 'size:4'],
            'exp_month' => ['required', 'string', 'max:2'],
            'exp_year' => ['required', 'string', 'max:4'],
            'signature' => ['nullable', 'string'],
            'reusable' => ['boolean'],
        ]);

        $user = $request->user();

        if (!$validated['reusable']) {
            return response()->json([
                'success' => false,
                'message' => 'This card cannot be saved for future charges.',
            ], 422);
        }

        // If the user has no cards yet, make this one the default
        $hasExistingCards = $user->cards()->exists();

        $card = $user->cards()->updateOrCreate(
            [
                'user_id' => $user->id,
                'authorization_code' => $validated['authorization_code'],
            ],
            [
                ...$validated,
                'is_default' => ! $hasExistingCards,
            ]
        );

        return response()->json([
            'success' => true,
            'card' => $card,
        ], 201);
    }

    /**
     * Delete a saved card.
     * DELETE /api/cards/{id}?user_id=123
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $user = $request->user();

        $card = $user->cards()->where('id', $id)->first();

        if (! $card) {
            return response()->json([
                'success' => false,
                'message' => 'Card not found.',
            ], 404);
        }

        $wasDefault = $card->is_default;
        $card->delete();

        // Promote another card to default if the deleted one was the default
        if ($wasDefault) {
            $user->cards()
                ->oldest('created_at')
                ->first()
                ?->update(['is_default' => true]);
        }

        return response()->json(['success' => true]);
    }
}
