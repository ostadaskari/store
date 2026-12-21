@php
    $resolvedSeoTitle = trim((string) ($seoTitle ?? '')) ?: 'شیرازچیپ | قطعات الکترونیک';
    if (!str_contains($resolvedSeoTitle, 'شیرازچیپ') && !str_contains($resolvedSeoTitle, 'شیراز چیپ')) {
        $resolvedSeoTitle .= ' | شیراز چیپ';
    }
    if (!preg_match('/shiraz\s*chip/i', $resolvedSeoTitle)) {
        $resolvedSeoTitle .= ' | ShirazChip';
    }
    $resolvedSeoDescription = trim((string) ($seoDescription ?? '')) ?: 'مشاهده محصولات و خدمات شیرازچیپ.';
    $providedKeywords = $seoKeywords ?? [];
    $providedKeywords = is_array($providedKeywords) ? $providedKeywords : explode(',', (string) $providedKeywords);
    $resolvedSeoKeywords = collect(['شیرازچیپ', 'شیراز چیپ', 'ShirazChip', 'Shiraz Chip'])
        ->merge($providedKeywords)
        ->map(fn ($keyword) => trim((string) $keyword))
        ->filter()
        ->unique()
        ->implode(', ');
    $resolvedCanonical = $canonicalUrl ?? url()->current();
    $resolvedRobots = $robots ?? 'noindex,follow';
    $resolvedImage = $seoImage ?? asset('design/image/logo (4).webp');
    $resolvedJsonLd = $jsonLd ?? [];
    if (isset($resolvedJsonLd['@type'])) {
        $resolvedJsonLd = [$resolvedJsonLd];
    }
@endphp
<title>{{ $resolvedSeoTitle }}</title>
<meta name="description" content="{{ $resolvedSeoDescription }}">
<meta name="keywords" content="{{ $resolvedSeoKeywords }}">
<meta name="robots" content="{{ $resolvedRobots }}">
<link rel="canonical" href="{{ $resolvedCanonical }}">
<meta property="og:type" content="{{ $ogType ?? 'website' }}">
<meta property="og:locale" content="fa_IR">
<meta property="og:site_name" content="شیرازچیپ | ShirazChip">
<meta property="og:title" content="{{ $resolvedSeoTitle }}">
<meta property="og:description" content="{{ $resolvedSeoDescription }}">
<meta property="og:url" content="{{ $resolvedCanonical }}">
<meta property="og:image" content="{{ $resolvedImage }}">
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="{{ $resolvedSeoTitle }}">
<meta name="twitter:description" content="{{ $resolvedSeoDescription }}">
<meta name="twitter:image" content="{{ $resolvedImage }}">
@foreach ($resolvedJsonLd as $schema)
    @if (is_array($schema) && $schema !== [])
        <script type="application/ld+json">{!! json_encode($schema, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) !!}</script>
    @endif
@endforeach
