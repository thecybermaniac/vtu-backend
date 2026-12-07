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
        Schema::create('user_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title');
            $table->string('description');
            $table->string('icon');           // e.g. "gift", "mail" — icon name string
            $table->string('link')->nullable(); // deep link or route e.g. "/profile/email"
            $table->string('type');            // e.g. "welcome_bonus", "email_verification"
            $table->decimal('reward', 10, 2)->default(0); // NGN reward amount
            $table->string('status')->default('pending'); // pending | completed
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('user_tasks');
    }
};
