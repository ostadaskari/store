<?php

namespace App\Http\Controllers\Front;

use App\Http\Controllers\Controller;
use App\Models\Warehouse\Category;
use App\Support\SeoUrl;
use Illuminate\View\View;

class CategoryDirectoryController extends Controller
{
    public function index(): View
    {
        $categories = Category::query()
            ->whereNull('parent_id')
            ->whereNotNull('slug')
            ->where('slug', '<>', '')
            ->orderBy('name')
            ->get(['id', 'name', 'slug']);

        $canonicalUrl = SeoUrl::route('categories.index');
        $seoTitle = 'همه دسته‌بندی‌های قطعات الکترونیک | شیراز چیپ | ShirazChip';
        $seoDescription = 'همه دسته‌بندی‌های قطعات الکترونیکی و صنعتی شیرازچیپ را ببینید و برای مشاهده محصولات هر دسته وارد آن شوید.';
        $seoKeywords = 'دسته بندی قطعات الکترونیک, دسته بندی قطعات الکترونیکی, خرید قطعات از شیراز';
        $robots = 'index,follow';

        $jsonLd = [[
            '@context' => 'https://schema.org',
            '@type' => 'CollectionPage',
            '@id' => $canonicalUrl . '#categories',
            'url' => $canonicalUrl,
            'name' => 'همه دسته‌بندی‌های قطعات الکترونیک',
            'description' => $seoDescription,
            'inLanguage' => 'fa-IR',
            'isPartOf' => ['@id' => 'https://shirazchip.ir/#website'],
        ], [
            '@context' => 'https://schema.org',
            '@type' => 'ItemList',
            'itemListElement' => $categories->values()->map(fn (Category $category, int $index) => [
                '@type' => 'ListItem',
                'position' => $index + 1,
                'name' => $category->name,
                'url' => SeoUrl::route('category.show', $category->slug),
            ])->all(),
        ]];

        return view('front.categories.index', compact(
            'categories',
            'canonicalUrl',
            'seoTitle',
            'seoDescription',
            'seoKeywords',
            'robots',
            'jsonLd'
        ));
    }
}
