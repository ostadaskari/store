<?php

namespace App\Http\Controllers\Front;

use App\Services\CaptchaService;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Warehouse\Category;
use App\Models\Warehouse\Product;
use App\Models\Review; // 🌟 اضافه کردن مدل Review
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Session;
use App\Support\SeoUrl;

class ProductController extends Controller
{
    public function show(Category $category, Product $product)
    {
        $header_title = $product->part_number;
        // --- 1) Validate product belongs to category ---
        if ($product->category_id !== $category->id) {
            abort(404);
        }

        // --- 2) Load all required relations ---
        $product->load([
            'coverImage',
            'images',
            'category',
            'price',
            'seo',
            'information',
            'featureValues.feature',
            'pdfs'
        ]);

        // 🌟 --- دریافت نظرات تایید شده این محصول به همراه اطلاعات کاربر ---
        $approvedReviews = Review::where('product_id', $product->id)
            ->where('status', 'approved')
            ->whereNotNull('comment') // 🌟 فقط نظراتی که متن دارند
            ->where('comment', '!=', '') // 🌟 و متنشان خالی نیست
            ->with('user')
            ->latest()
            ->get();

        // --- 3) Related products ---
        $parent = $product->category;
        while ($parent->parent_id !== null) {
            $parent = $parent->parent;
        }

        $categoryIds = [$parent->id];
        $categoryIds = array_merge($categoryIds, $parent->getAllChildrenIds());

        $relatedProducts = Product::whereIn('category_id', $categoryIds)
            ->where('id', '!=', $product->id)
            ->inRandomOrder()
            ->take(4)
            ->get();

        // --- 4) Build breadcrumbs recursively ---
        $breadcrumbs = collect();
        $current = $product->category;
        while ($current) {
            $breadcrumbs->prepend($current);
            $current = $current->parent;
        }

        $cartItem = \Cart::get($product->id);
        $currentCartQty = $cartItem ? $cartItem->quantity : 1;

        $productName = trim((string) ($product->information?->title ?: $product->part_number));
        $plainDescription = trim(strip_tags((string) ($product->information?->description ?? '')));
        $fallbackProductTitle = $productName === trim((string) $product->part_number)
            ? $productName
            : $productName . ' (' . $product->part_number . ')';
        $seoTitle = trim((string) ($product->seo?->meta_title ?? '')) ?: $fallbackProductTitle . ' | شیرازچیپ';
        $seoKeywords = trim((string) ($product->seo?->meta_keywords ?? ''));
        $seoDescription = trim((string) ($product->seo?->meta_description ?? ''));
        if ($seoDescription === '') {
            $seoDescription = $plainDescription !== ''
                ? \Illuminate\Support\Str::limit($plainDescription, 160, '')
                : 'مشاهده مشخصات و وضعیت خرید قطعه ' . $product->part_number . ' در شیرازچیپ.';
        }

        $canonicalUrl = SeoUrl::route('front.product.show', [$category, $product]);
        $hasUsefulProductDetails = $plainDescription !== ''
            || trim((string) $product->mfg) !== ''
            || $product->featureValues->isNotEmpty();
        $robots = $hasUsefulProductDetails ? 'index,follow' : 'noindex,follow';
        $jsonLdProduct = [
            '@context' => 'https://schema.org',
            '@type' => 'Product',
            '@id' => $canonicalUrl . '#product',
            'url' => $canonicalUrl,
            'name' => $productName,
            'description' => $plainDescription !== '' ? $plainDescription : $productName,
            'image' => $product->coverImage?->url ? [asset($product->coverImage->url)] : null,
        ];
        if (trim((string) $product->mfg) !== '') {
            $jsonLdProduct['brand'] = [
                '@type' => 'Brand',
                'name' => trim((string) $product->mfg),
            ];
        }
        $displayPriceToman = (float) ($product->display_price_toman ?? 0);
        if ($displayPriceToman > 0 && $product->store_sellable_qty > 0) {
            $jsonLdProduct['offers'] = [
                '@type' => 'Offer',
                'url' => $canonicalUrl,
                'priceCurrency' => 'IRR',
                'price' => number_format($displayPriceToman * 10, 0, '.', ''),
                'availability' => 'https://schema.org/InStock',
            ];
        }
        if ($product->rating_count > 0) {
            $jsonLdProduct['aggregateRating'] = [
                '@type' => 'AggregateRating',
                'ratingValue' => round((float) $product->rating_avg, 1),
                'reviewCount' => (int) $product->rating_count,
                'bestRating' => 5,
                'worstRating' => 1,
            ];
        }
        $jsonLdProduct = array_filter($jsonLdProduct, fn ($value) => $value !== null && $value !== '');
        $jsonLd = [$jsonLdProduct, [
            '@context' => 'https://schema.org',
            '@type' => 'BreadcrumbList',
            'itemListElement' => collect([['name' => 'خانه', 'url' => SeoUrl::route('home')]])
                ->concat($breadcrumbs->map(fn ($crumb) => [
                    'name' => $crumb->name,
                    'url' => SeoUrl::route('category.show', $crumb->slug),
                ]))
                ->push(['name' => $productName, 'url' => $canonicalUrl])
                ->values()
                ->map(fn ($item, $index) => [
                    '@type' => 'ListItem',
                    'position' => $index + 1,
                    'name' => $item['name'],
                    'item' => $item['url'],
                ])->all(),
        ]];
        $seoImage = $product->coverImage?->url ? asset($product->coverImage->url) : null;
        $ogType = 'product';

        // 🌟 ارسال $approvedReviews به صفحه ویو
        return view('front.products.single', compact(
            'product',
            'relatedProducts',
            'breadcrumbs',
            'header_title',
            'currentCartQty',
            'approvedReviews',
            'seoTitle',
            'seoKeywords',
            'seoDescription',
            'canonicalUrl',
            'robots',
            'jsonLd',
            'seoImage',
            'ogType'
        ));
    }

    public function addToWishlist(Request $request)
    {
        try{
            return response()->json(['success'],200);
        } catch (\Exception $e) {
            return response()->json(['error' => $e->getMessage()], 500);
        }
    }

    // 🌟 --- متد جدید برای ذخیره دیدگاه و امتیاز ستاره‌ای کاربر ---


    public function storeReview(Request $request, Product $product)
    {
        $request->validate([
            'rating'  => 'required|integer|min:1|max:5',
            'comment' => 'nullable|string|max:1000',
        ]);

        $userId = Auth::check() ? Auth::id() : null;
        $ipAddress = $request->ip();
        $hasComment = !empty(trim($request->comment));

        try {
            if (!$hasComment) {
                // ثبت امتیاز ستاره‌ای آنی (بدون نیاز به کپچا)
                $attributes = [
                    'product_id' => $product->id,
                    'comment'    => '',
                ];

                if ($userId) {
                    $attributes['user_id'] = $userId;
                } else {
                    $attributes['ip_address'] = $ipAddress;
                }

                Review::updateOrCreate($attributes, [
                    'rating'     => $request->rating,
                    'status'     => 'approved',
                    'user_id'    => $userId,
                    'ip_address' => $ipAddress,
                ]);
                // محاسبه میانگین جدید و تعداد کل نظرات تایید شده
                $approvedReviews = $product->reviews()->where('status', 'approved')->whereNotNull('rating')->get();
                $averageRating = round($approvedReviews->avg('rating'), 1);
                $reviewsCount = $approvedReviews->count();

                return response()->json([
                    'success' => true,
                    'message' => 'امتیاز شما با موفقیت ثبت شد.',
                    'average_rating' => $averageRating,
                    'reviews_count'  => $reviewsCount
                ]);
            } else {
                // 🌟 بررسی کپچا فقط برای ثبت دیدگاه متنی
                if (!CaptchaService::verify($request->captcha, 'product_review')) {
                    return response()->json([
                        'success' => false,
                        'message' => 'کد امنیتی وارد شده صحیح نیست. لطفاً دوباره تلاش کنید.'
                    ], 422);
                }

                // ثبت دیدگاه متنی کامل
                Review::create([
                    'user_id'    => $userId,
                    'ip_address' => $ipAddress,
                    'product_id' => $product->id,
                    'rating'     => $request->rating,
                    'comment'    => $request->comment,
                    'status'     => 'pending',
                ]);

                return response()->json([
                    'success' => true,
                    'message' => 'دیدگاه شما با موفقیت ثبت شد و پس از تایید مدیر نمایش داده خواهد شد.'
                ]);
            }
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'خطایی رخ داد. لطفاً دوباره تلاش کنید.'
            ], 500);
        }
    }
}
