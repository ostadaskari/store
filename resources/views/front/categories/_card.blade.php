@php
    $icon = match ($category->slug) {
        'passive-components', 'resistors' => 'resistor',
        'semiconductors' => 'cpu',
        'connectors' => 'connector',
        'power' => 'battery',
        'embedded-solutions' => 'circuit-board',
        'circuit-protection' => 'fuse',
        'power-products' => 'transformer',
        'opto-electronics', 'optoelectronics' => 'led',
        'sensors' => 'sensor',
        'electromechanical' => 'relay',
        'aluminium-electrolytic-capacitors---smd', 'capacitors' => 'capacitor',
        'displays' => '7-segment-display',
        default => 'chip',
    };
@endphp
<a class="sc-category-card" href="{{ route('category.show', $category->slug) }}">
    <span class="sc-category-card__icon" aria-hidden="true">
        <img src="{{ asset('design/icons/electronics/'.$icon.'.png') }}" alt="" width="58" height="58" loading="lazy" decoding="async">
    </span>
    <bdi class="sc-category-card__name">{{ $category->name }}</bdi>
    <span class="sc-category-card__action">مشاهده محصولات <i class="bi bi-arrow-left" aria-hidden="true"></i></span>
</a>
