<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            // Which vendor API a vendor_code belongs to: v2 ids are numbers
            // (2682), v1 codes are strings (mtn-1gb-350). A code must never be
            // sent to the wrong API, so products are filtered by the active driver.
            $table->string('source', 10)->default('v2')->after('id');

            // What the vendor charged us at the last sync. A plan whose selling
            // price is below this would lose money on every sale.
            $table->bigInteger('cost_kobo')->nullable()->after('price_kobo');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['service', 'provider', 'vendor_code']);
            $table->unique(['source', 'service', 'provider', 'vendor_code']);
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropUnique(['source', 'service', 'provider', 'vendor_code']);
        });

        Schema::table('products', function (Blueprint $table) {
            $table->unique(['service', 'provider', 'vendor_code']);
            $table->dropColumn(['source', 'cost_kobo']);
        });
    }
};
