<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deposits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Our own reference, generated before Paystack is ever called, so a
            // reference always belongs to exactly one user.
            $table->string('reference', 100)->unique();

            $table->string('purpose', 20)->default('wallet_funding'); // wallet_funding | card_link
            $table->bigInteger('amount_kobo');
            $table->string('currency', 3)->default('NGN');
            $table->string('status', 20)->default('pending');         // pending | success | failed
            $table->string('channel', 30)->nullable();
            $table->string('gateway_response')->nullable();
            $table->unsignedBigInteger('user_card_id')->nullable(); // card saved by a card_link deposit
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('credited_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
            $table->index(['status', 'created_at']); // for reconciling stuck pending deposits
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('deposits');
    }
};
