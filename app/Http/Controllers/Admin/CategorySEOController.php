<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CategorySeo;
use App\Models\Warehouse\Category;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class CategorySEOController extends Controller
{
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $categories = Category::query()
            ->when($q !== '', fn ($query) => $query->where('name', 'like', '%' . $q . '%'))
            ->orderBy('name')
            ->paginate(25)
            ->withQueryString();

        $ids = $categories->getCollection()->pluck('id');
        $seoByCategory = CategorySeo::whereIn('warehouse_category_id', $ids)->get()->keyBy('warehouse_category_id');
        $productCounts = DB::connection('warehouse')->table('products')
            ->select('category_id')
            ->selectRaw('COUNT(*) AS products_count')
            ->whereIn('category_id', $ids)
            ->groupBy('category_id')
            ->pluck('products_count', 'category_id');

        $categories->getCollection()->transform(function ($category) use ($seoByCategory, $productCounts) {
            $category->seoRecord = $seoByCategory->get($category->id);
            $category->products_count = (int) $productCounts->get($category->id, 0);

            return $category;
        });

        return view('admin.category_seo.index', [
            'categories' => $categories,
            'q' => $q,
            'header_title' => 'مدیریت SEO دسته‌ها',
        ]);
    }

    public function save(Request $request)
    {
        $data = $request->validate([
            'warehouse_category_id' => ['required', 'integer'],
            'meta_title' => ['nullable', 'string', 'max:255'],
            'meta_description' => ['nullable', 'string', 'max:1000'],
            'seo_description' => ['nullable', 'string', 'max:5000'],
        ]);

        abort_unless(Category::whereKey($data['warehouse_category_id'])->exists(), 404);

        CategorySeo::updateOrCreate(
            ['warehouse_category_id' => $data['warehouse_category_id']],
            [
                'meta_title' => $data['meta_title'] ?? null,
                'meta_description' => $data['meta_description'] ?? null,
                'seo_description' => $data['seo_description'] ?? null,
            ]
        );

        return redirect()->route('category_seo.index', $request->only('q', 'page'))
            ->with('success', 'تنظیمات SEO دسته ذخیره شد.');
    }
}
