@extends('admin.layouts.app')

@section('content')
    <div class="container px-0" dir="rtl">
        <div class="seven mt-3"><h1>مدیریت SEO دسته‌ها</h1></div>
        @if (session('success'))
            <div class="alert alert-success">{{ session('success') }}</div>
        @endif
        <form method="GET" action="{{ route('category_seo.index') }}" class="card p-3 mb-3">
            <label for="category-search" class="form-label">جستجو بر اساس نام دسته</label>
            <div class="d-flex gap-2">
                <input id="category-search" name="q" value="{{ $q }}" class="form-control" type="search">
                <button class="btn btn-primary" type="submit">جستجو</button>
                @if ($q !== '') <a class="btn btn-outline-secondary" href="{{ route('category_seo.index') }}">پاک‌کردن</a> @endif
            </div>
        </form>

        <div class="table-responsive card p-2">
            <table class="table table-hover align-middle" dir="rtl">
                <thead><tr><th>دسته</th><th>محصول</th><th>وضعیت</th><th>عنوان و توضیح</th><th>توضیح دسته</th><th>ذخیره</th></tr></thead>
                <tbody>
                @forelse ($categories as $category)
                    @php($seo = $category->seoRecord)
                    <tr>
                        <td><strong>{{ $category->name }}</strong><br><small dir="ltr">{{ $category->slug }}</small>
                            <form id="category-seo-{{ $category->id }}" method="POST" action="{{ route('category_seo.save') }}">@csrf
                                <input type="hidden" name="warehouse_category_id" value="{{ $category->id }}">
                            </form>
                        </td>
                        <td>{{ number_format($category->products_count) }}</td>
                        <td>@if (trim((string) ($seo?->meta_title ?? '')) && trim((string) ($seo?->meta_description ?? '')))<span class="badge bg-success">کامل</span>@else<span class="badge bg-warning text-dark">ناقص</span>@endif</td>
                        <td style="min-width:260px">
                            <div class="category-seo-form">
                                <input form="category-seo-{{ $category->id }}" class="form-control mb-2 seo-title" name="meta_title" maxlength="255" value="{{ $seo?->meta_title }}" placeholder="عنوان متا">
                                <small class="text-muted title-count"></small>
                                <textarea form="category-seo-{{ $category->id }}" class="form-control mt-2 seo-description" name="meta_description" rows="2" maxlength="1000" placeholder="توضیح متا">{{ $seo?->meta_description }}</textarea>
                                <small class="text-muted description-count"></small>
                                <div class="border rounded p-2 mt-2 snippet-preview">
                                    <div class="text-primary preview-title" data-fallback="{{ $category->name . ' | خرید از شیرازچیپ' }}">{{ $seo?->meta_title ?: $category->name . ' | خرید از شیرازچیپ' }}</div>
                                    <small class="text-success">{{ route('category.show', $category->slug) }}</small>
                                    <div class="preview-description small" data-fallback="{{ 'مشاهده محصولات دسته ' . $category->name . ' در فروشگاه شیرازچیپ.' }}">{{ $seo?->meta_description ?: 'مشاهده محصولات دسته ' . $category->name . ' در فروشگاه شیرازچیپ.' }}</div>
                            </div>
                        </td>
                        <td style="min-width:220px"><textarea form="category-seo-{{ $category->id }}" class="form-control" name="seo_description" rows="4" maxlength="5000" placeholder="توضیح اختیاری و مفید برای خریدار">{{ $seo?->seo_description }}</textarea></td>
                        <td><button class="btn btn-sm btn-success" type="submit" form="category-seo-{{ $category->id }}">ذخیره</button></td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="text-center">دسته‌ای پیدا نشد.</td></tr>
                @endforelse
                </tbody>
            </table>
            {{ $categories->links() }}
        </div>
    </div>
@endsection

@section('script')
<script>
    document.querySelectorAll('.category-seo-form').forEach((form) => {
        const title = form.querySelector('.seo-title');
        const description = form.querySelector('.seo-description');
        const titleCount = form.querySelector('.title-count');
        const descriptionCount = form.querySelector('.description-count');
        const previewTitle = form.querySelector('.preview-title');
        const previewDescription = form.querySelector('.preview-description');
        const update = () => {
            titleCount.textContent = `${title.value.length} نویسه`;
            descriptionCount.textContent = `${description.value.length} نویسه`;
            previewTitle.textContent = title.value || previewTitle.dataset.fallback || previewTitle.textContent;
            previewDescription.textContent = description.value || previewDescription.dataset.fallback || previewDescription.textContent;
        };
        title.addEventListener('input', update);
        description.addEventListener('input', update);
        update();
    });
</script>
@endsection
