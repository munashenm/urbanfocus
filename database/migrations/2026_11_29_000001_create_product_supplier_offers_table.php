<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per (product, supplier) that carries the product. Written by
 * suppliers:tag --apply (links) and suppliers:offers-refresh (cost/stock/feed time).
 * INTERNAL ONLY: never exposed in customer-facing output. Creates no products and
 * changes no prices or stock by itself.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('product_supplier_offers')) {
            return;
        }
        Schema::create('product_supplier_offers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('product_id')->index();
            $table->string('supplier', 32);             // canonical key (config/suppliers.php)
            $table->string('supplier_sku')->nullable();  // the supplier's own code when known
            $table->decimal('cost_excl', 12, 2)->nullable(); // ex VAT; null = unknown/untrusted
            $table->integer('stock_qty')->nullable();
            $table->timestamp('feed_updated_at')->nullable();
            $table->string('matched_by', 32)->nullable(); // skus_txt | sku | supplier_sku | ean | tag
            $table->timestamps();
            $table->unique(['product_id', 'supplier'], 'pso_product_supplier_unique');
            $table->index('supplier');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_supplier_offers');
    }
};
