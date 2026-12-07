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
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name')->nullable();
            $table->timestampTz('name_last_changed')->nullable();
            $table->string('email')->unique()->nullable();
            $table->timestamp('email_verified_at')->nullable();
            $table->timestampTz('email_last_changed')->nullable();
            $table->string('phone')->unique();
            $table->string('phone_verified_at')->nullable();
            $table->timestampTz('phone_last_changed')->nullable();
            $table->string('avatar')->nullable();
            $table->string('balance')->default("0");
            $table->string('points')->default("0");
            $table->integer('level')->default(1);
            $table->string('dob')->nullable();
            $table->string('nin')->nullable();
            $table->string('gender')->nullable();
            $table->string('address')->nullable();
            $table->timestampTz('address_last_changed')->nullable();
            $table->string('state')->nullable();
            $table->string('lga')->nullable();
            $table->string('referral_code')->nullable();
            $table->string('referred_by')->nullable();
            $table->jsonb('settings')->nullable();
            $table->string('password');
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
