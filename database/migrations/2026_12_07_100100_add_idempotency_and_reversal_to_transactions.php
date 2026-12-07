<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            // Lets a caller safely retry: same (user, key) returns the original
            // transaction instead of moving money twice.
            $table->string('idempotency_key', 100)->nullable()->after('reference');

            // Set on a refund credit; points at the debit it reversed.
            $table->unsignedBigInteger('reverses_transaction_id')->nullable()->after('idempotency_key');

            // NULLs are allowed many times; a real key can only appear once per user.
            $table->unique(['user_id', 'idempotency_key']);

            // A debit can be reversed at most once.
            $table->unique('reverses_transaction_id');
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropUnique(['user_id', 'idempotency_key']);
            $table->dropUnique(['reverses_transaction_id']);
            $table->dropColumn(['idempotency_key', 'reverses_transaction_id']);
        });
    }
};
