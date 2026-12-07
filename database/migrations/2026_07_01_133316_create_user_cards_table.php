<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('user_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            // Paystack authorization details
            $table->string('authorization_code');
            $table->string('bank')->nullable();
            $table->string('card_type')->nullable(); // e.g. "visa debit"
            $table->string('brand')->nullable();     // e.g. "visa"
            $table->string('last4', 4);
            $table->string('exp_month', 2);
            $table->string('exp_year', 4);
            $table->string('signature')->nullable();
            $table->boolean('reusable')->default(true);
            $table->boolean('is_default')->default(false);

            $table->timestamps();

            // A user should never have the same authorization stored twice
            $table->unique(['user_id', 'authorization_code']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_cards');
    }
};
