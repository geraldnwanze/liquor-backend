<?php

namespace App\Services\Inventory;

use App\Enums\StockReason;
use App\Models\InventoryMovement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ProductVariant;
use Illuminate\Support\Collection;

/**
 * Reserved stock is held for an unpaid order. Paying turns the reservation into a sale; expiry or cancellation
 * releases it. All methods must run inside the caller's DB transaction and lock variant rows in ascending id
 * order, so concurrent orders cannot deadlock or oversell.
 */
class StockReservations
{
    /**
     * @param  list<string>  $variantIds
     * @return Collection<string, ProductVariant> locked variants (with product) keyed by id, including the bottle behind
     *                                            any case asked for
     */
    public function lock(array $variantIds): Collection
    {
        // Which bottle a case belongs to never changes after it is created, so it is safe to read before locking.
        $bottleIds = ProductVariant::query()->whereIn('id', $variantIds)->whereNotNull('pack_of_variant_id')->pluck('pack_of_variant_id')->all();
        $ids = array_values(array_unique([...$variantIds, ...$bottleIds]));
        sort($ids);

        $locked = ProductVariant::query()->whereIn('id', $ids)->orderBy('id')->lockForUpdate()->with('product')->get()->keyBy('id');
        // So a case's availability is read from the locked bottle row, not a second, unlocked query.
        $locked->filter->isPack()->each(fn (ProductVariant $pack) => $pack->setRelation('packOf', $locked->get($pack->pack_of_variant_id)));

        return $locked;
    }

    /**
     * Bottles needed from each stock row, so loose bottles and cases of the same drink are counted together.
     *
     * @param  Collection<string, ProductVariant>  $variants  keyed by id
     * @param  array<string, int>  $quantities  variant id => quantity
     * @return array<string, int> stock variant id => bottles
     */
    public function demand(Collection $variants, array $quantities): array
    {
        $demand = [];
        foreach ($quantities as $id => $quantity) {
            if ($variant = $variants->get($id)) {
                $demand[$variant->stockVariantId()] = ($demand[$variant->stockVariantId()] ?? 0) + $quantity * $variant->packSize();
            }
        }

        return $demand;
    }

    /**
     * @param  Collection<string, ProductVariant>  $locked
     * @param  array<string, int>  $quantities  variant id => quantity
     */
    public function hold(Collection $locked, array $quantities): void
    {
        foreach ($this->demand($locked, $quantities) as $id => $bottles) {
            $stock = $locked->get($id);
            if (! $stock || $stock->on_hand - $stock->reserved < $bottles) {
                throw new InsufficientStockException('Not enough stock'.($stock ? " for {$stock->sku}" : '').'.');
            }
            $stock->forceFill(['reserved' => $stock->reserved + $bottles])->save();
        }
    }

    public function release(Order $order): void
    {
        $quantities = $this->quantities($order);
        foreach ($this->lock(array_keys($quantities)) as $id => $variant) {
            $variant->forceFill(['reserved' => max(0, $variant->reserved - $quantities[$id])])->save();
        }
    }

    /** Payment confirmed: the reserved units leave the shelf. Writes a 'sale' ledger row per variant. */
    public function commit(Order $order): void
    {
        $quantities = $this->quantities($order);
        foreach ($this->lock(array_keys($quantities)) as $id => $variant) {
            $quantity = $quantities[$id];
            $variant->forceFill([
                'reserved' => max(0, $variant->reserved - $quantity),
                'on_hand' => $variant->on_hand - $quantity,
            ])->save();

            InventoryMovement::create([
                'product_variant_id' => $id,
                'delta' => -$quantity,
                'on_hand_after' => $variant->on_hand,
                'reason' => StockReason::Sale,
                'note' => "Order {$order->reference}",
            ]);
        }
    }

    /** A paid order was cancelled before it left: its units go back on the shelf, with a ledger entry per variant. */
    public function restock(Order $order): void
    {
        $quantities = $this->quantities($order);
        foreach ($this->lock(array_keys($quantities)) as $id => $variant) {
            $variant->forceFill(['on_hand' => $variant->on_hand + $quantities[$id]])->save();
            InventoryMovement::create([
                'product_variant_id' => $id,
                'delta' => $quantities[$id],
                'on_hand_after' => $variant->on_hand,
                'reason' => StockReason::OrderCancelled,
                'note' => "Order {$order->reference} cancelled",
            ]);
        }
    }

    /**
     * Fulfils an order whose reservation was already released (a payment that arrived after expiry). Succeeds only if
     * every line is still in stock; otherwise changes nothing and returns false.
     */
    public function sellDirectly(Order $order): bool
    {
        if ($order->items->contains(fn (OrderItem $item) => $item->stockVariantId() === null)) {
            return false; // a variant was deleted since the order was placed
        }
        $quantities = $this->quantities($order);

        $locked = $this->lock(array_keys($quantities));
        foreach ($quantities as $id => $quantity) {
            if (! isset($locked[$id]) || $locked[$id]->available() < $quantity) {
                return false;
            }
        }

        foreach ($quantities as $id => $quantity) {
            $variant = $locked[$id];
            $variant->forceFill(['on_hand' => $variant->on_hand - $quantity])->save();
            InventoryMovement::create([
                'product_variant_id' => $id,
                'delta' => -$quantity,
                'on_hand_after' => $variant->on_hand,
                'reason' => StockReason::Sale,
                'note' => "Order {$order->reference} (paid after reservation expired)",
            ]);
        }

        return true;
    }

    /** @return array<string, int> stock variant id => bottles (variants deleted since the order are skipped) */
    private function quantities(Order $order): array
    {
        $out = [];
        foreach ($order->items as $item) {
            if (($id = $item->stockVariantId()) !== null) {
                $out[$id] = ($out[$id] ?? 0) + $item->quantity * $item->packSize();
            }
        }

        return $out;
    }
}
