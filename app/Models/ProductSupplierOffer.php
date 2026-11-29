<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** INTERNAL ONLY: per-supplier cost/stock for a product. Never render to customers. */
class ProductSupplierOffer extends Model
{
    protected $fillable = ['product_id', 'supplier', 'supplier_sku', 'cost_excl', 'stock_qty', 'feed_updated_at', 'matched_by'];

    protected $casts = [
        'cost_excl' => 'float',
        'stock_qty' => 'integer',
        'feed_updated_at' => 'datetime',
    ];

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
