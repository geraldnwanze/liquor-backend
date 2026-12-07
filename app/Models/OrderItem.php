<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['order_id', 'product_variant_id', 'stock_variant_id', 'sku', 'product_name', 'variant_name', 'unit_price_kobo', 'quantity', 'units_per_pack', 'line_total_kobo'])]
class OrderItem extends Model
{
    use HasUuids;

    /** Bottles in each one ordered: more than 1 for a case. */
    public function packSize(): int
    {
        return max(1, (int) $this->units_per_pack);
    }

    /** The variant whose stock this line was taken from; null once that variant no longer exists. */
    public function stockVariantId(): ?string
    {
        return $this->packSize() > 1 ? $this->stock_variant_id : $this->product_variant_id;
    }

    /** @return BelongsTo<Order, $this> */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /** @return BelongsTo<ProductVariant, $this> */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }
}
