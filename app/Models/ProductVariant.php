<?php

namespace App\Models;

use App\Enums\ProductStatus;
use Database\Factories\ProductVariantFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

#[Fillable(['product_id', 'pack_of_variant_id', 'units_per_pack', 'sku', 'barcode', 'name', 'volume_ml', 'price_kobo', 'sale_price_kobo', 'cost_price_kobo', 'low_stock_threshold', 'is_active', 'sort_order'])]
class ProductVariant extends Model
{
    /** @use HasFactory<ProductVariantFactory> */
    use HasFactory, HasUuids, SoftDeletes;

    protected static function booted(): void
    {
        // Cart lines are throwaway shopping state, not records: a deleted variant simply drops out of every cart.
        static::deleting(fn (self $variant) => CartItem::where('product_variant_id', $variant->id)->delete());
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    /** Sellable only while the variant is active and its product is live (not draft, archived or discontinued). */
    public function isPurchasable(): bool
    {
        return $this->is_active && $this->product?->status === ProductStatus::Active;
    }

    /** A case: sold out of its bottle variant's stock, holding none of its own. */
    public function isPack(): bool
    {
        return $this->pack_of_variant_id !== null;
    }

    /** How many bottles one of these takes from stock. */
    public function packSize(): int
    {
        return $this->isPack() ? max(1, (int) $this->units_per_pack) : 1;
    }

    /** The variant whose on_hand and reserved counts this one sells from. */
    public function stockVariantId(): string
    {
        return $this->pack_of_variant_id ?? $this->id;
    }

    /** How many of this variant can still be sold once $bottlesTaken of the shared stock are spoken for. */
    public function availableAfter(int $bottlesTaken): int
    {
        $stock = $this->isPack() ? $this->packOf : $this;
        if ($stock === null) {
            return 0; // the bottle variant has been deleted
        }

        return intdiv(max(0, $stock->on_hand - $stock->reserved - $bottlesTaken), $this->packSize());
    }

    /** Stock that can still be sold: on hand minus reservations held for pending orders. */
    public function available(): int
    {
        return $this->availableAfter(0);
    }

    public function isLowStock(): bool
    {
        if ($this->isPack()) {
            return $this->available() > 0 && $this->packOf->isLowStock();
        }

        return $this->available() > 0 && $this->available() <= $this->low_stock_threshold;
    }

    /** Effective selling price in kobo; a sale price only applies when it is genuinely lower. */
    public function effectivePriceKobo(): int
    {
        $sale = $this->sale_price_kobo;

        return $sale !== null && $sale < $this->price_kobo ? $sale : $this->price_kobo;
    }

    /** @return BelongsTo<Product, $this> */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** @return BelongsTo<ProductVariant, $this> */
    public function packOf(): BelongsTo
    {
        return $this->belongsTo(self::class, 'pack_of_variant_id');
    }

    /** @return HasMany<ProductVariant, $this> */
    public function packs(): HasMany
    {
        return $this->hasMany(self::class, 'pack_of_variant_id');
    }

    /** @return HasMany<InventoryMovement, $this> */
    public function movements(): HasMany
    {
        return $this->hasMany(InventoryMovement::class);
    }
}
