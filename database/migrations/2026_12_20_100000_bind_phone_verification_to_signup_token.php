<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('phone_verifications', function (Blueprint $table) {
            // Proof of WHO verified the number. verify-otp hands the real owner a random
            // token and we keep only its hash; complete-signup must present it. Without
            // this, anyone who knew a verified number could finish the signup.
            $table->string('signup_token_hash', 64)->nullable()->after('verified');

            // A verified number is only good for a short while.
            $table->timestamp('expires_at')->nullable()->after('verified_at');
        });
    }

    public function down(): void
    {
        Schema::table('phone_verifications', function (Blueprint $table) {
            $table->dropColumn(['signup_token_hash', 'expires_at']);
        });
    }
};
