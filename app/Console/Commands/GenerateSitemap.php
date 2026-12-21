<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Spatie\Sitemap\Sitemap;
use Spatie\Sitemap\Tags\Url;
use App\Models\Warehouse\Product;
use App\Models\Warehouse\Category;
use Carbon\Carbon;

class GenerateSitemap extends Command
{
    protected $signature = 'sitemap:generate';
    protected $description = 'Automatically generate sitemap XML for products and categories';

    public function handle()
    {
        $sitemap = Sitemap::create();
        $seenUrls = [];

        // 1. Homepage
        $homeUrl = $this->absoluteRoute('home');
        $seenUrls[$homeUrl] = true;
        $sitemap->add(
            Url::create($homeUrl)
                ->setPriority(1.0)
                ->setChangeFrequency(Url::CHANGE_FREQUENCY_DAILY)
        );

        foreach (['about', 'contact'] as $page) {
            $pageUrl = $this->absoluteRoute($page);
            if (isset($seenUrls[$pageUrl])) {
                continue;
            }
            $seenUrls[$pageUrl] = true;
            $sitemap->add(
                Url::create($pageUrl)
                    ->setPriority(0.5)
                    ->setChangeFrequency(Url::CHANGE_FREQUENCY_MONTHLY)
            );
        }

        // Categories are indexable when their own subtree has at least one currently sellable product.
        $categoryRows = Category::get(['id', 'parent_id', 'slug']);
        $parentsById = $categoryRows->keyBy('id')->map(fn ($category) => $category->parent_id);
        $eligibleCategoryIds = [];
        $sellableCategoryIds = Product::query()
            ->whereStoreSellable()
            ->whereNotNull('category_id')
            ->distinct()
            ->pluck('category_id');
        foreach ($sellableCategoryIds as $categoryId) {
            $currentId = (int) $categoryId;
            while ($currentId > 0 && !isset($eligibleCategoryIds[$currentId])) {
                $eligibleCategoryIds[$currentId] = true;
                $currentId = (int) ($parentsById->get($currentId) ?? 0);
            }
        }

        // 2. Add eligible categories only.
        Category::whereIn('id', array_keys($eligibleCategoryIds))->chunk(100, function ($categories) use ($sitemap, &$seenUrls) {
            foreach ($categories as $category) {
                if ($category->slug) {
                    $categoryUrl = $this->absoluteRoute('category.show', $category->slug);
                    if (isset($seenUrls[$categoryUrl])) {
                        continue;
                    }
                    $seenUrls[$categoryUrl] = true;
                    $sitemap->add(
                        Url::create($categoryUrl)
                            ->setPriority(0.8)
                            ->setChangeFrequency(Url::CHANGE_FREQUENCY_WEEKLY)
                    );
                }
            }
        });

        // 3. Add products with valid routes and enough real detail to be indexable.
        Product::with(['category', 'information', 'featureValues'])
            ->select('id', 'category_id', 'slug', 'part_number', 'mfg', 'updated_at')
            ->chunk(500, function ($products) use ($sitemap, &$seenUrls) {
                foreach ($products as $product) {
                    // This route requires both an existing category slug and a real product slug.
                    $categorySlug = $product->category?->slug;
                    $productSlug  = $product->slug;

                    $hasUsefulProductDetails = trim((string) $product->mfg) !== ''
                        || trim(strip_tags((string) ($product->information?->description ?? ''))) !== ''
                        || $product->featureValues->isNotEmpty();

                    if ($categorySlug && $productSlug && $hasUsefulProductDetails) {
                        $productUrl = $this->absoluteRoute('front.product.show', [
                            'category' => $categorySlug,
                            'product'  => $productSlug
                        ]);
                        if (isset($seenUrls[$productUrl])) {
                            continue;
                        }
                        $seenUrls[$productUrl] = true;
                        $url = Url::create($productUrl)
                            ->setPriority(0.9)
                            ->setChangeFrequency(Url::CHANGE_FREQUENCY_DAILY);

                        if ($product->updated_at) {
                            $url->setLastModificationDate(Carbon::parse($product->updated_at));
                        }

                        $sitemap->add($url);
                    }
                }
            });

        $path = public_path('sitemap.xml');
        $sitemap->writeToFile($path);
        $this->info('Sitemap successfully generated at ' . $path);
    }

    private function absoluteRoute(string $name, mixed $parameters = []): string
    {
        $baseUrl = app()->environment('production')
            ? 'https://shirazchip.ir'
            : rtrim((string) config('app.url'), '/');

        return $baseUrl . route($name, $parameters, false);
    }
}
