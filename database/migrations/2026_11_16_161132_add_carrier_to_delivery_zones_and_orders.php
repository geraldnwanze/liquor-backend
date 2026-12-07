<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Null means we deliver ourselves (the fee is whatever staff set for the zone). Otherwise the courier's key.
        Schema::table('delivery_zones', function (Blueprint $table) {
            $table->string('carrier', 20)->nullable()->after('fee_kobo');
        });
        // A copy taken when the order is placed, so later zone edits never rewrite what a customer was told.
        Schema::table('orders', function (Blueprint $table) {
            $table->string('delivery_carrier', 20)->nullable()->after('delivery_zone_name');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn('delivery_carrier');
        });
        Schema::table('delivery_zones', function (Blueprint $table) {
            $table->dropColumn('carrier');
        });
    }
};
