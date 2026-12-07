<?php

use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\ProductVariant;

function productWithVariant(array $product = [], array $variant = []): Product
{
    $p = Product::factory()->create($product);
    ProductVariant::factory()->for($p)->create($variant);

    return $p;
}

it('lists only published products with formatted naira prices', function () {
    productWithVariant(['name' => 'Visible Rum', 'slug' => 'visible-rum']);
    productWithVariant(['name' => 'Hidden Draft', 'slug' => 'hidden-draft', 'status' => 'draft']);
    productWithVariant(['name' => 'Old Gin', 'slug' => 'old-gin', 'status' => 'archived']);

    $this->getJson('/api/v1/products')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.slug', 'visible-rum')
        ->assertJsonPath('data.0.price_from.formatted', '₦25,000')
        ->assertJsonPath('data.0.price_from.currency', 'NGN')
        ->assertJsonPath('data.0.variant_count', 1)
        ->assertJsonStructure(['data', 'links', 'meta' => ['current_page', 'total']]);
});

it('never exposes cost price or raw stock counts', function () {
    $p = productWithVariant(['slug' => 'x']);

    $json = $this->getJson('/api/v1/products/'.$p->slug)->assertOk()->json();

    expect(json_encode($json))->not->toContain('cost_price')->not->toContain('on_hand')->not->toContain('reserved');
});

it('returns 404 for draft products', function () {
    $p = productWithVariant(['status' => 'draft']);

    $this->getJson('/api/v1/products/'.$p->slug)->assertNotFound();
});

it('shows a sale price only when it is lower than the regular price', function () {
    $real = productWithVariant(['slug' => 'real'], ['sale_price_kobo' => 2_000_000]);
    $fake = productWithVariant(['slug' => 'fake'], ['sale_price_kobo' => 3_000_000]);

    $this->getJson('/api/v1/products/real')->assertJsonPath('data.variants.0.sale_price.formatted', '₦20,000');
    $this->getJson('/api/v1/products/fake')->assertJsonPath('data.variants.0.sale_price', null);
});

it('reports out-of-stock variants and honours reservations', function () {
    productWithVariant(['slug' => 'gone'], ['on_hand' => 5, 'reserved' => 5]);

    $this->getJson('/api/v1/products/gone')->assertJsonPath('data.variants.0.in_stock', false);
    $this->getJson('/api/v1/products?in_stock=1')->assertJsonCount(0, 'data');
});

it('filters by category including children, brand, price and search', function () {
    $whiskey = Category::factory()->create(['slug' => 'whiskey']);
    $scotch = Category::factory()->create(['slug' => 'scotch', 'parent_id' => $whiskey->id]);
    $brand = Brand::factory()->create(['slug' => 'glen', 'name' => 'Glen Demo']);
    productWithVariant(['slug' => 'a', 'name' => 'Single Malt', 'category_id' => $scotch->id, 'brand_id' => $brand->id]);
    productWithVariant(['slug' => 'b', 'name' => 'Cheap Vodka'], ['price_kobo' => 500_000]);

    $this->getJson('/api/v1/products?category=whiskey')->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/products?brand=glen')->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/products?q=vodka')->assertJsonPath('data.0.slug', 'b');
    $this->getJson('/api/v1/products?max_price=10000')->assertJsonPath('data.0.slug', 'b');
});

it('sorts by price', function () {
    productWithVariant(['slug' => 'pricey'], ['price_kobo' => 9_000_000]);
    productWithVariant(['slug' => 'cheap'], ['price_kobo' => 1_000_000]);

    $this->getJson('/api/v1/products?sort=price_asc')->assertJsonPath('data.0.slug', 'cheap');
    $this->getJson('/api/v1/products?sort=price_desc')->assertJsonPath('data.0.slug', 'pricey');
});

it('rejects invalid query parameters', function () {
    $this->getJson('/api/v1/products?sort=bogus&per_page=500')->assertUnprocessable();
});

it('lists the category tree and returns 404 for unknown or inactive categories', function () {
    $parent = Category::factory()->create(['slug' => 'spirits']);
    Category::factory()->create(['slug' => 'rum', 'parent_id' => $parent->id]);
    Category::factory()->create(['slug' => 'secret', 'is_active' => false]);

    $this->getJson('/api/v1/categories')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.children.0.slug', 'rum');
    $this->getJson('/api/v1/categories/secret')->assertNotFound();
});

it('includes the primary image and does not N+1', function () {
    $p = productWithVariant(['slug' => 'pic']);
    ProductImage::factory()->for($p)->create(['url' => 'https://img.test/a.jpg']);
    productWithVariant();
    productWithVariant();

    DB::enableQueryLog();
    $this->getJson('/api/v1/products')->assertJsonFragment(['url' => 'https://img.test/a.jpg']);

    expect(count(DB::getQueryLog()))->toBeLessThan(10);
});

it('exposes the parent on a category so the storefront can validate nested URLs', function () {
    $parent = Category::factory()->create(['slug' => 'spirits', 'name' => 'Spirits']);
    Category::factory()->create(['slug' => 'whiskey', 'parent_id' => $parent->id]);

    $this->getJson('/api/v1/categories/whiskey')->assertOk()->assertJsonPath('data.parent.slug', 'spirits');
    $this->getJson('/api/v1/categories/spirits')->assertOk()->assertJsonPath('data.children.0.slug', 'whiskey');
});

it('serves the category list from a persistent cache store', function () {
    config(['cache.default' => 'database']);
    $parent = Category::factory()->create(['slug' => 'spirits']);
    Category::factory()->create(['slug' => 'rum', 'parent_id' => $parent->id]);

    $this->getJson('/api/v1/categories')->assertOk()->assertJsonPath('data.0.children.0.slug', 'rum');
    // Second call is a cache hit: this is where an Eloquent collection used to fail to unserialize.
    $this->getJson('/api/v1/categories')->assertOk()->assertJsonPath('data.0.children.0.slug', 'rum');
});

it('offers a quick-add variant only for a single in-stock variant', function () {
    $single = productWithVariant(['slug' => 'single'], ['on_hand' => 5, 'reserved' => 0]);
    $gone = productWithVariant(['slug' => 'gone-single'], ['on_hand' => 2, 'reserved' => 2]);
    $many = productWithVariant(['slug' => 'many'], ['on_hand' => 5, 'reserved' => 0]);
    ProductVariant::factory()->for($many)->create(['on_hand' => 5, 'reserved' => 0]);

    $rows = collect($this->getJson('/api/v1/products')->assertOk()->json('data'))->keyBy('slug');

    expect($rows['single']['quick_add_variant_id'])->toBe($single->variants()->first()->id)
        ->and($rows['gone-single']['quick_add_variant_id'])->toBeNull()
        ->and($rows['many']['quick_add_variant_id'])->toBeNull();
});

it('filters by several brands and by sale', function () {
    $a = Brand::factory()->create(['slug' => 'alpha']);
    $b = Brand::factory()->create(['slug' => 'beta']);
    $c = Brand::factory()->create(['slug' => 'gamma']);
    productWithVariant(['slug' => 'p-a', 'brand_id' => $a->id], ['sale_price_kobo' => 1_000_000]);
    productWithVariant(['slug' => 'p-b', 'brand_id' => $b->id]);
    productWithVariant(['slug' => 'p-c', 'brand_id' => $c->id]);

    $slugs = fn (string $query) => collect($this->getJson('/api/v1/products?'.$query)->assertOk()->json('data'))->pluck('slug')->sort()->values()->all();

    expect($slugs('brand=alpha,beta'))->toBe(['p-a', 'p-b'])
        ->and($slugs('on_sale=1'))->toBe(['p-a'])
        ->and($slugs('on_sale=1&brand=beta'))->toBe([]);
});

it('reports category, brand and price facets for published products only', function () {
    $wine = Category::factory()->create(['name' => 'Wine', 'slug' => 'wine', 'parent_id' => null]);
    $red = Category::factory()->create(['name' => 'Red', 'slug' => 'red', 'parent_id' => $wine->id]);
    $brand = Brand::factory()->create(['name' => 'Alpha', 'slug' => 'alpha']);
    productWithVariant(['slug' => 'one', 'category_id' => $red->id, 'brand_id' => $brand->id], ['price_kobo' => 1_000_000]);
    productWithVariant(['slug' => 'two', 'category_id' => $wine->id, 'brand_id' => $brand->id], ['price_kobo' => 5_000_000]);
    productWithVariant(['slug' => 'draft', 'category_id' => $red->id, 'brand_id' => $brand->id, 'status' => 'draft'], ['price_kobo' => 99_000_000]);

    $data = $this->getJson('/api/v1/products/facets')->assertOk()->json('data');

    expect($data['categories'][0])->toMatchArray(['slug' => 'wine', 'count' => 2])
        ->and($data['categories'][0]['children'][0])->toMatchArray(['slug' => 'red', 'count' => 1])
        ->and($data['brands'][0])->toMatchArray(['slug' => 'alpha', 'count' => 2])
        ->and($data['price'])->toBe(['min' => 10000, 'max' => 50000]);
});

it('counts brand facets inside the category being viewed', function () {
    $wine = Category::factory()->create(['slug' => 'wine', 'parent_id' => null]);
    $rum = Category::factory()->create(['slug' => 'rum', 'parent_id' => null]);
    $brand = Brand::factory()->create(['slug' => 'alpha']);
    productWithVariant(['slug' => 'w1', 'category_id' => $wine->id, 'brand_id' => $brand->id]);
    productWithVariant(['slug' => 'r1', 'category_id' => $rum->id, 'brand_id' => $brand->id]);
    productWithVariant(['slug' => 'r2', 'category_id' => $rum->id, 'brand_id' => $brand->id]);

    $this->getJson('/api/v1/products/facets?category=rum')->assertJsonPath('data.brands.0.count', 2);
    $this->getJson('/api/v1/products/facets')->assertJsonPath('data.brands.0.count', 3);
});
