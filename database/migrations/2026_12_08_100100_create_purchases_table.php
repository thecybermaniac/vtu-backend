<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per purchase attempt. status: created → debited → success
        // | pending | failed | needs_review. A failed purchase that took money
        // always has a refund_transaction_id.
        Schema::create('purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('service', 20);                 // airtime|data|betting|electricity|tv
            $table->string('provider', 50);
            $table->string('customer_ref', 100);           // phone / meter / smartcard / betting id
            $table->foreignId('product_id')->nullable()->constrained('products')->nullOnDelete();
            $table->bigInteger('amount_kobo');

            $table->string('status', 20)->default('created');

            // Sent to the vendor; deterministic so we can always requery it.
            $table->string('request_id', 64)->unique();
            // Supplied by our own client; one purchase per (user, key).
            $table->string('idempotency_key', 100);
            $table->string('fingerprint', 64);             // detects a key reused for a different request

            $table->unsignedBigInteger('debit_transaction_id')->nullable();
            $table->unsignedBigInteger('refund_transaction_id')->nullable();

            $table->string('vendor_reference')->nullable();
            $table->string('vendor_message')->nullable();
            $table->json('vendor_data')->nullable();
            $table->text('token')->nullable();             // electricity token etc. (encrypted by the model)
            $table->json('meta')->nullable();
            $table->string('failure_reason')->nullable();

            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('submitted_at')->nullable(); // set BEFORE the vendor call
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'idempotency_key']);
            $table->index(['status', 'updated_at']);
            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchases');
    }
};
