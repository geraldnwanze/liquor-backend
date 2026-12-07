<?php

use App\Models\Order;
use App\Models\ProductVariant;
use App\Services\Inventory\StockReservations;
use App\Services\Orders\OrderLifecycle;

beforeEach(fn () => ikejaZone());

/** A bottle in stock and a case of six cut from it. @return array{0: ProductVariant, 1: ProductVariant} */
function bottleAndCase(int $bottles = 20, array $case = []): array
{
    $bottle = sellableVariant(['price_kobo' => 1_000_000, 'on_hand' => $bottles]);

    return [$bottle, ProductVariant::factory()->packOf($bottle)->create(['price_kobo' => 5_400_000, ...$case])];
}

it('sells a case at its own price and reserves its bottles', function () {
    [$bottle, $case] = bottleAndCase();

    $res = checkout(addToCart($case, 2))->assertCreated();

    $res->assertJsonPath('data.subtotal.kobo', 10_800_000)->assertJsonPath('data.items.0.units_per_pack', 6);
    expect($bottle->refresh()->reserved)->toBe(12)->and($case->refresh()->reserved)->toBe(0)->and($case->available())->toBe(1);
});

it('counts loose bottles and cases against the same stock in the cart', function (bool $caseFirst) {
    [$bottle, $case] = bottleAndCase(bottles: 10);
    [$first, $firstQuantity, $second, $secondQuantity] = $caseFirst ? [$case, 1, $bottle, 5] : [$bottle, 5, $case, 1];
    $token = addToCart($first, $firstQuantity);

    guest($token)->postJson('/api/v1/cart/items', ['variant_id' => $second->id, 'quantity' => $secondQuantity])
        ->assertUnprocessable()->assertJsonPath('code', 'insufficient_stock');
})->with(['case then bottles' => true, 'bottles then case' => false]);

it('flags a cart and refuses checkout when stock no longer covers both lines', function () {
    [$bottle, $case] = bottleAndCase(bottles: 10);
    $token = addToCart($bottle, 4, addToCart($case));
    $bottle->forceFill(['on_hand' => 9])->save();

    guest($token)->getJson('/api/v1/cart')->assertJsonPath('data.has_issues', true);
    checkout($token)->assertUnprocessable()->assertJsonPath('code', 'cart_has_issues');
    expect($bottle->refresh()->reserved)->toBe(0);
});

it('counts a case as its bottles toward the order limit', function () {
    config(['commerce.max_units_per_order' => 12]);
    [$bottle, $case] = bottleAndCase(bottles: 100);

    checkout(addToCart($bottle, 1, addToCart($case, 2)))->assertUnprocessable()->assertJsonPath('code', 'order_limit');
    checkout(addToCart($case, 2))->assertCreated();
});

it('moves bottle stock when a case order is paid for and later cancelled', function () {
    [$bottle, $case] = bottleAndCase();
    $order = Order::firstWhere('reference', checkout(addToCart($bottle, 2, addToCart($case)))->json('data.reference'));
    $stock = app(StockReservations::class);

    $stock->commit($order->load('items'));
    expect($bottle->refresh()->only(['on_hand', 'reserved']))->toBe(['on_hand' => 12, 'reserved' => 0]);

    $stock->restock($order);
    expect($bottle->refresh()->on_hand)->toBe(20);
});

it('releases the bottles of an unpaid case order, using the pack size it was bought at', function () {
    [$bottle, $case] = bottleAndCase();
    $order = Order::firstWhere('reference', checkout(addToCart($case))->json('data.reference'));
    $case->forceFill(['units_per_pack' => 12])->save();

    app(OrderLifecycle::class)->cancel($order);

    expect($bottle->refresh()->reserved)->toBe(0);
});

it('fulfils a late-paid order holding both a case and loose bottles only if both still fit', function (int $onHand, bool $sold) {
    [$bottle, $case] = bottleAndCase();
    $order = Order::firstWhere('reference', checkout(addToCart($bottle, 2, addToCart($case)))->json('data.reference'));
    app(OrderLifecycle::class)->cancel($order);
    $bottle->forceFill(['on_hand' => $onHand])->save();

    expect(app(StockReservations::class)->sellDirectly($order->load('items')))->toBe($sold)
        ->and($bottle->refresh()->on_hand)->toBe($sold ? $onHand - 8 : $onHand);
})->with(['enough' => [8, true], 'one short' => [7, false]]);

it('shows cards the bottle price and the product page both choices', function () {
    [$bottle, $case] = bottleAndCase();

    guest()->getJson('/api/v1/products')->assertJsonPath('data.0.price_from.kobo', 1_000_000)
        ->assertJsonPath('data.0.variant_count', 1)->assertJsonPath('data.0.quick_add_variant_id', $bottle->id);
    $variants = collect(guest()->getJson("/api/v1/products/{$bottle->product->slug}")->json('data.variants'))->keyBy('id');

    expect($variants[$case->id])->toMatchArray(['units_per_pack' => 6, 'pack_of_variant_id' => $bottle->id, 'in_stock' => true]);
    guest()->getJson('/api/v1/products?min_price=50000')->assertJsonCount(0, 'data');
});

it('keeps a case in the in-stock filter only while there are enough bottles for one', function (int $bottles, int $found) {
    [$bottle] = bottleAndCase(bottles: $bottles);
    $bottle->update(['is_active' => false]);

    guest()->getJson('/api/v1/products?in_stock=1')->assertJsonCount($found, 'data');
})->with(['a full case' => [6, 1], 'one short' => [5, 0]]);

describe('staff', function () {
    beforeEach(function () {
        $this->staff = orderStaff('super-admin');
        $this->bottle = sellableVariant();
    });

    $payload = fn (ProductVariant $bottle, array $over = []) => [
        'sku' => 'CASE-1', 'name' => 'Case of 6', 'price_kobo' => 5_400_000,
        'pack_of_variant_id' => $bottle->id, 'units_per_pack' => 6, ...$over,
    ];

    it('adds a case of a bottle', function () use ($payload) {
        asStaff($this->staff)->postJson("/api/v1/admin/products/{$this->bottle->product_id}/variants", $payload($this->bottle))
            ->assertCreated()->assertJsonPath('data.units_per_pack', 6)->assertJsonPath('data.available', 1);
    });

    it('rejects a case that is not cut from a single bottle of the same product', function (Closure $over, string $field) use ($payload) {
        asStaff($this->staff)->postJson("/api/v1/admin/products/{$this->bottle->product_id}/variants", $payload($this->bottle, $over($this->bottle)))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
    })->with([
        'another product\'s bottle' => [fn () => ['pack_of_variant_id' => sellableVariant()->id], 'pack_of_variant_id'],
        'a case of a case' => [fn ($bottle) => ['pack_of_variant_id' => ProductVariant::factory()->packOf($bottle)->create()->id], 'pack_of_variant_id'],
        'a pack of one' => [fn () => ['units_per_pack' => 1], 'units_per_pack'],
        'opening stock' => [fn () => ['initial_stock' => 3], 'initial_stock'],
    ]);

    it('keeps stock on the bottle and protects it while cases are sold from it', function () {
        $case = ProductVariant::factory()->packOf($this->bottle)->create();
        $this->bottle->forceFill(['on_hand' => 0])->save();

        asStaff($this->staff)->postJson("/api/v1/admin/variants/{$case->id}/stock", ['delta' => 5, 'reason' => 'received'])
            ->assertUnprocessable()->assertJsonPath('code', 'variant_is_case');
        asStaff($this->staff)->deleteJson("/api/v1/admin/variants/{$this->bottle->id}")
            ->assertConflict()->assertJsonPath('code', 'variant_has_cases');
        asStaff($this->staff)->putJson("/api/v1/admin/variants/{$case->id}", ['units_per_pack' => 12])
            ->assertUnprocessable()->assertJsonValidationErrors('units_per_pack');
    });

    it('points a duplicated case at the duplicated bottle', function () {
        ProductVariant::factory()->packOf($this->bottle)->create();

        $variants = collect(asStaff($this->staff)->postJson("/api/v1/admin/products/{$this->bottle->product_id}/duplicate")->assertCreated()->json('data.variants'));

        $copiedBottle = $variants->firstWhere('units_per_pack', 1);
        expect($variants->firstWhere('units_per_pack', 6)['pack_of_variant_id'])->toBe($copiedBottle['id']);
    });
});
