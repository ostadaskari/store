<?php

namespace App\Http\Controllers\Front;

use App\Http\Controllers\Controller;
use App\Models\Warehouse\Category;
use App\Models\Warehouse\Product;
use App\Models\CategorySeo;
use App\Support\SeoUrl;
use Illuminate\Http\Request;

class CategoryController extends Controller
{
    public function show(Request $request, $slug)
    {
        // Find the current category by slug
        $category = Category::where('slug', $slug)
            ->with(['childrenRecursive', 'parent'])
            ->firstOrFail();
        $categorySeo = CategorySeo::where('warehouse_category_id', $category->id)->first();
        $header_title = $category->name;
        $canonicalUrl = SeoUrl::route('category.show', $category->slug);
        $pageNumber = max(1, (int) $request->query('page', 1));
        if ($pageNumber > 1) {
            $canonicalUrl .= '?page=' . $pageNumber;
        }
        $hasFilter = count(array_diff(array_keys($request->query()), ['page'])) > 0;

        // Get breadcrumb chain
        $breadcrumbs = collect([]);
        $parent = $category;
        while ($parent) {
            $breadcrumbs->prepend($parent);
            $parent = $parent->parent;
        }
        $categoryPathName = $breadcrumbs->pluck('name')->implode('، ');
        $seoTitle = trim((string) ($categorySeo?->meta_title ?? '')) ?: $categoryPathName . ' | خرید از شیرازچیپ';
        $seoDescription = trim((string) ($categorySeo?->meta_description ?? ''))
            ?: 'مشاهده محصولات دسته ' . $categoryPathName . ' در فروشگاه شیرازچیپ.';
        $seoKeywords = $categoryPathName . ', قطعات الکترونیک, خرید قطعات الکترونیک';

        // Subcategories
        $subcategories = $category->childrenRecursive;

        //  Collect all child IDs
        $categoryIds = $category->allDescendantIds();

        //  Get products that belong to any of those leaf categories
        $productQuery = Product::whereIn('category_id', $categoryIds)
            ->with(['coverImage', 'category']);

        if ($request->input('in_stock', '1') === '1') {
            $productQuery->whereStoreSellable();
        }

        $products = $productQuery
            ->paginate(16)
            ->withQueryString();
        $robots = $hasFilter || $products->isEmpty() ? 'noindex,follow' : 'index,follow';

        $jsonLd = [[
            '@context' => 'https://schema.org',
            '@type' => 'CollectionPage',
            '@id' => $canonicalUrl . '#collection',
            'url' => $canonicalUrl,
            'name' => $category->name,
            'description' => trim((string) ($categorySeo?->seo_description ?? '')) ?: $category->name,
            'inLanguage' => 'fa-IR',
            'isPartOf' => ['@id' => 'https://shirazchip.ir/#website'],
        ], [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => collect([['name' => 'خانه', 'url' => SeoUrl::route('home')]])
                ->concat($breadcrumbs->map(fn ($crumb) => [
                    'name' => $crumb->name,
                    'url' => SeoUrl::route('category.show', $crumb->slug),
                ]))
                ->values()
                ->map(fn ($item, $index) => [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $item['name'],
                    'item' => $item['url'],
                ])->all(),
        ]];
        $itemListProducts = $products->getCollection()
            ->filter(fn ($product) => $product->category?->slug && $product->slug)
            ->values();
        if ($itemListProducts->isNotEmpty()) {
            $jsonLd[] = [
                '@context' => 'https://schema.org',
                '@type' => 'ItemList',
            'itemListElement' => $itemListProducts->map(fn ($product, $index) => [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'url' => SeoUrl::route('front.product.show', [$product->category, $product]),
                    'name' => $product->part_number,
                ])->all(),
            ];
        }

        // Full category tree for sidebar
        $allCategories = Category::whereNull('parent_id')->with('childrenRecursive')->get();

        return view('front.categories.show', compact(
            'header_title',
            'category',
            'breadcrumbs',
            'subcategories',
            'products',
            'allCategories'
            , 'seoTitle', 'seoDescription', 'seoKeywords', 'canonicalUrl', 'robots', 'jsonLd', 'categorySeo'
        ));
    }
}
