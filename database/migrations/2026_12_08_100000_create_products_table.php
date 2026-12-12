<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The server-side price list. The client picks a product; the price
        // always comes from here, never from the request.
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('service', 20);                 // data | tv
            $table->string('provider', 50);                // mtn, glo, dstv, gotv, ...
            $table->string('vendor_code', 100);            // the vendor's variation id
            $table->string('name');
            $table->string('category', 50)->nullable();    // daily / weekly / monthly ...
            $table->string('validity', 50)->nullable();
            $table->bigInteger('price_kobo');              // what the customer is charged
            $table->bigInteger('list_price_kobo')->nullable(); // strike-through price, display only
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->unique(['service', 'provider', 'vendor_code']);
            $table->index(['service', 'provider', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('products');
    }
};
