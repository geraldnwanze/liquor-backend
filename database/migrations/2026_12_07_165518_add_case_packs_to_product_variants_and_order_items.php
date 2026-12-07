<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A case is a variant that holds no stock of its own: it is sold out of its bottle variant's stock.
        Schema::table('product_variants', function (Blueprint $table) {
            $table->foreignUuid('pack_of_variant_id')->nullable()->after('product_id')->constrained('product_variants')->nullOnDelete();
            $table->unsignedSmallInteger('units_per_pack')->default(1)->after('volume_ml');
        });
        // Copied when the order is placed, so stock is released or returned to the right bottle, in the right number.
        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignUuid('stock_variant_id')->nullable()->after('product_variant_id')->constrained('product_variants')->nullOnDelete();
            $table->unsignedSmallInteger('units_per_pack')->default(1)->after('quantity');
        });
    }

    public function down(): void
    {
        Schema::table('order_items', function (Blueprint $table) {
            $table->dropConstrainedForeignId('stock_variant_id');
            $table->dropColumn('units_per_pack');
        });
        Schema::table('product_variants', function (Blueprint $table) {
            $table->dropConstrainedForeignId('pack_of_variant_id');
            $table->dropColumn('units_per_pack');
        });
    }
};
