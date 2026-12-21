@extends('front.layouts.app')

@section('content')
    <main class="container sc-category-directory sc-category-section topPadd" aria-labelledby="category-directory-title">
        <nav class="sc-category-directory__breadcrumb" aria-label="مسیر صفحه">
            <ol class="breadcrumb bg-light p-2 rounded">
                <li class="breadcrumb-item"><a href="{{ route('home') }}">خانه</a></li>
                <li class="breadcrumb-item active" aria-current="page">همه دسته‌بندی‌ها</li>
            </ol>
        </nav>

        <header class="sc-category-directory__heading">
            <span class="sc-section-heading__eyebrow">فهرست کامل دسته‌بندی‌های محصولات</span>
            <h1 id="category-directory-title">از میان همه دسته‌بندی‌ها انتخاب کنید</h1>
            <p>دستهٔ موردنظرتان را پیدا کنید و محصولات مرتبط را ببینید.</p>
        </header>

        @if ($categories->isNotEmpty())
            <div class="sc-category-grid sc-category-directory__grid">
                @foreach ($categories as $category)
                    @include('front.categories._card', ['category' => $category])
                @endforeach
            </div>
        @else
            <p class="sc-category-directory__empty">در حال حاضر دسته‌بندی‌ای برای نمایش وجود ندارد.</p>
        @endif
    </main>
@endsection
