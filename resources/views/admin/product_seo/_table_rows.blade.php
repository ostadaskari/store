<table class="table table-hover table-striped align-middle mb-0 text-center" dir="rtl">
    <thead class="table-blue">
    <tr>
        <th style="width: 3%;">#</th>
        <th style="width: 12%;">Part Number</th>
        <th style="width: 20%;">Meta Title</th>
        <th style="width: 30%;">Meta Description</th>
        <th style="width: 25%;">Meta Keywords</th>
        <th style="width: 10%;">عملیات</th>
    </tr>
    </thead>
    <tbody>
    @foreach($products as $i => $product)
        @php
            $seo = $product->seo;
            $incomplete = !($seo && trim((string) $seo->meta_title) !== '' && trim((string) $seo->meta_description) !== '');
        @endphp
        <tr data-part="{{ $product->part_number }}" class="{{ $incomplete ? 'metaFontBg' : '' }}">
            <td>{{ ($products->currentPage()-1)*$products->perPage() + $loop->iteration }}</td>
            <td><strong class="{{ $incomplete ? 'metaFontcolor' : '' }}">{{ $product->part_number }}</strong></td>

            <td>
                <input type="text" name="meta_title" maxlength="255" class="form-control table-input seo-title" value="{{ $seo->meta_title ?? '' }}">
                <small class="text-muted title-count"></small>
            </td>
            <td>
                <textarea name="meta_description" class="form-control table-input seo-description" rows="1">{{ $seo->meta_description ?? '' }}</textarea>
                <small class="text-muted description-count"></small>
                <div class="small border rounded p-1 mt-1 snippet-preview">
                    @php($fallbackTitle = $product->information?->title ? $product->information->title . ' (' . $product->part_number . ')' : $product->part_number)
                    <span class="text-primary preview-title" data-fallback="{{ $fallbackTitle . ' | شیرازچیپ' }}">{{ $seo?->meta_title ?: ($fallbackTitle . ' | شیرازچیپ') }}</span><br>
                    @if ($product->category && $product->slug)
                        <span class="text-success">{{ route('front.product.show', [$product->category, $product]) }}</span>
                    @else
                        <span class="text-muted">نشانی عمومی معتبر برای محصول موجود نیست</span>
                    @endif
                    <span class="preview-description" data-fallback="{{ 'مشاهده مشخصات و وضعیت خرید قطعه ' . $product->part_number . ' در شیرازچیپ.' }}">{{ $seo?->meta_description ?: 'مشاهده مشخصات و وضعیت خرید قطعه ' . $product->part_number . ' در شیرازچیپ.' }}</span>
                </div>
            </td>
            <td><input type="text" name="meta_keywords" class="form-control table-input" value="{{ $seo->meta_keywords ?? '' }}"></td>

            <td style="white-space:nowrap;">
                <button class="btn btn-sm btn-success save-seo">
                    <svg  viewBox="0 0 24 24" fill="currentColor"
                         width="16" height="16" style="vertical-align: middle; margin-left: 4px;">
                        <path d="M3 17.25V21h3.75L17.81 9.94l-3.75-3.75L3 17.25zM20.71 7.04a1.003 1.003 0 0 0 0-1.41l-2.34-2.34a1.003 1.003 0 0 0-1.41 0l-1.83 1.83 3.75 3.75 1.83-1.83z"/>
                    </svg>
                    ذخیره
                </button>
            </td>
        </tr>
    @endforeach
    </tbody>
</table>
