<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\OrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Resources\Catalog\ProductListResource;
use App\Http\Resources\Catalog\ProductResource;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Expression;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Facades\DB;

class ProductController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'category' => ['nullable', 'string', 'max:120'],
            'brand' => ['nullable', 'string', 'max:500'],
            'on_sale' => ['nullable', 'boolean'],
            'q' => ['nullable', 'string', 'max:100'],
            'min_price' => ['nullable', 'integer', 'min:0'],
            'max_price' => ['nullable', 'integer', 'min:0'],
            'in_stock' => ['nullable', 'boolean'],
            'sort' => ['nullable', 'in:newest,price_asc,price_desc,name'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:48'],
        ]);

        $query = Product::query()->published()->withRating()
            ->with(['brand:id,name,slug', 'category:id,name,slug', 'images' => fn ($q) => $q->limit(1), 'variants.packOf'])
            ->when($validated['category'] ?? null, function ($q, string $slug) {
                // A parent category includes its children.
                $ids = Category::where('slug', $slug)->orWhereHas('parent', fn ($p) => $p->where('slug', $slug))->pluck('id');
                $q->whereIn('category_id', $ids);
            })
            // One brand slug, or several separated by commas.
            ->when($validated['brand'] ?? null, fn ($q, string $slugs) => $q->whereHas('brand', fn ($b) => $b->whereIn('slug', array_slice(array_filter(explode(',', $slugs)), 0, 20))))
            ->when($request->boolean('on_sale'), fn ($q) => $q->whereHas('variants', fn ($v) => $v->where('is_active', true)->whereNotNull('sale_price_kobo')->whereColumn('sale_price_kobo', '<', 'price_kobo')))
            ->when($validated['q'] ?? null, fn ($q, string $term) => $this->search($q, $term))
            ->when(isset($validated['min_price']) || isset($validated['max_price']), fn ($q) => $q->whereHas('variants', function ($v) use ($validated) {
                $v->where('is_active', true)->whereNull('pack_of_variant_id')
                    ->when(isset($validated['min_price']), fn ($x) => $x->where('price_kobo', '>=', $validated['min_price'] * 100))
                    ->when(isset($validated['max_price']), fn ($x) => $x->where('price_kobo', '<=', $validated['max_price'] * 100));
            }))
            ->when($request->boolean('in_stock'), fn ($q) => $q->whereHas('variants', fn ($v) => $v->where('is_active', true)->where(fn ($stock) => $stock
                ->whereColumn('on_hand', '>', 'reserved')
                // A case is in stock when its bottle has enough for one, even if loose bottles are not on sale.
                ->orWhereExists(fn ($bottle) => $bottle->from('product_variants as bottle')
                    ->whereColumn('bottle.id', 'product_variants.pack_of_variant_id')
                    ->whereNull('bottle.deleted_at')
                    ->whereRaw('bottle.on_hand - bottle.reserved >= product_variants.units_per_pack')))));

        // With a search term and no chosen order, the best matches (name first, then brand or category) lead.
        if (($validated['q'] ?? null) && ! isset($validated['sort'])) {
            $this->orderByRelevance($query, $validated['q']);
        }

        match ($validated['sort'] ?? 'newest') {
            'name' => $query->orderBy('name'),
            'price_asc' => $query->orderBy($this->minPrice(), 'asc'),
            'price_desc' => $query->orderBy($this->minPrice(), 'desc'),
            default => $query->latest('id'),
        };

        return ProductListResource::collection($query->paginate($validated['per_page'] ?? 24)->withQueryString());
    }

    /**
     * Every word must match somewhere: the product name, brand, category (or its parent), or the description,
     * tasting notes and country. So "scotch whisky" finds a whiskey described as a single-malt scotch.
     *
     * @param  Builder<Product>  $query
     */
    private function search(Builder $query, string $term): void
    {
        foreach (array_slice(preg_split('/\s+/', trim($term), -1, PREG_SPLIT_NO_EMPTY) ?: [], 0, 6) as $word) {
            $like = '%'.addcslashes($word, '%_\\').'%';
            $query->where(fn (Builder $w) => $w
                ->where('name', 'like', $like)
                ->orWhere('short_description', 'like', $like)
                ->orWhere('description', 'like', $like)
                ->orWhere('tasting_notes', 'like', $like)
                ->orWhere('country_of_origin', 'like', $like)
                ->orWhereHas('brand', fn ($b) => $b->where('name', 'like', $like))
                ->orWhereHas('category', fn ($c) => $c->where('name', 'like', $like)->orWhereHas('parent', fn ($p) => $p->where('name', 'like', $like))));
        }
    }

    /** @param  Builder<Product>  $query */
    private function orderByRelevance(Builder $query, string $term): void
    {
        $like = '%'.addcslashes(trim($term), '%_\\').'%';
        $query->orderByRaw(
            'case when products.name like ? then 0 when exists (select 1 from brands where brands.id = products.brand_id and brands.name like ?) '
            .'or exists (select 1 from categories where categories.id = products.category_id and categories.name like ?) then 1 else 2 end',
            [$like, $like, $like],
        );
    }

    /** Products with paid sales in the last 90 days, most units first. Empty until something has sold. */
    /**
     * What a shopper can narrow by, with how many products each choice has: categories (children folded into their
     * parent), brands, and the price range. Counts follow the search text, so the sidebar matches the results.
     */
    public function facets(Request $request): JsonResponse
    {
        $validated = $request->validate(['q' => ['nullable', 'string', 'max:100'], 'category' => ['nullable', 'string', 'max:120']]);
        $base = fn () => Product::query()->published()->when($validated['q'] ?? null, fn ($q, string $term) => $this->search($q, $term));

        $perCategory = $base()->whereNotNull('category_id')->groupBy('category_id')->selectRaw('category_id, count(*) as n')->pluck('n', 'category_id');
        $categories = Category::active()->orderBy('sort_order')->get(['id', 'parent_id', 'name', 'slug']);
        $tree = $categories->whereNull('parent_id')->map(function (Category $parent) use ($categories, $perCategory) {
            $children = $categories->where('parent_id', $parent->id)->map(fn (Category $c) => ['slug' => $c->slug, 'name' => $c->name, 'count' => (int) ($perCategory[$c->id] ?? 0)])
                ->filter(fn (array $c) => $c['count'] > 0)->values();

            return ['slug' => $parent->slug, 'name' => $parent->name, 'count' => (int) ($perCategory[$parent->id] ?? 0) + $children->sum('count'), 'children' => $children];
        })->filter(fn (array $c) => $c['count'] > 0)->values();

        // Brand counts follow the category being viewed (a parent includes its children); category counts do not.
        $categoryIds = ($validated['category'] ?? null) ? Category::where('slug', $validated['category'])->orWhereHas('parent', fn ($p) => $p->where('slug', $validated['category']))->pluck('id') : null;
        $perBrand = $base()->when($categoryIds, fn ($q) => $q->whereIn('category_id', $categoryIds))->whereNotNull('brand_id')->groupBy('brand_id')->selectRaw('brand_id, count(*) as n')->pluck('n', 'brand_id');
        $brands = Brand::active()->orderBy('name')->get(['id', 'name', 'slug'])
            ->map(fn (Brand $b) => ['slug' => $b->slug, 'name' => $b->name, 'count' => (int) ($perBrand[$b->id] ?? 0)])
            ->filter(fn (array $b) => $b['count'] > 0)->sortByDesc('count')->values();

        $prices = ProductVariant::query()->where('is_active', true)->whereNull('pack_of_variant_id')->whereHas('product', fn ($p) => $p->published())->selectRaw('min(price_kobo) as low, max(price_kobo) as high')->first();

        return response()->json(['data' => [
            'categories' => $tree,
            'brands' => $brands,
            'price' => ['min' => (int) floor(($prices->low ?? 0) / 100), 'max' => (int) ceil(($prices->high ?? 0) / 100)],
        ]]);
    }

    public function bestSellers(Request $request): AnonymousResourceCollection
    {
        $limit = min(24, max(1, (int) $request->integer('limit', 8)));
        $sold = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->join('product_variants', 'product_variants.id', '=', 'order_items.product_variant_id')
            ->where('orders.status', OrderStatus::Paid->value)
            ->where('orders.paid_at', '>=', now()->subDays(90))
            ->groupBy('product_variants.product_id')
            ->orderByRaw('sum(order_items.quantity * order_items.units_per_pack) desc')
            ->limit($limit)
            ->pluck('product_variants.product_id');

        $products = Product::query()->published()->withRating()
            ->with(['brand:id,name,slug', 'category:id,name,slug', 'images' => fn ($q) => $q->limit(1), 'variants.packOf'])
            ->whereIn('id', $sold)->get()
            ->sortBy(fn (Product $p) => $sold->search($p->id))->values();

        return ProductListResource::collection($products);
    }

    public function show(string $slug): ProductResource
    {
        $product = Product::query()->published()->withRating()
            ->with(['brand', 'category', 'images', 'variants.packOf'])
            ->where('slug', $slug)
            ->firstOrFail();

        return new ProductResource($product);
    }

    private function minPrice(): Expression
    {
        return DB::raw('(select min(price_kobo) from product_variants where product_variants.product_id = products.id and product_variants.deleted_at is null and is_active = 1)');
    }
}
