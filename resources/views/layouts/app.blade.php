<!DOCTYPE html>
<html lang="en-ZA">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', config('app.name'))</title>
    <meta name="description" content="@yield('meta_description', config('seo.defaults.description'))">
    @php $seoRobots = app(\App\Services\SeoIndexPolicy::class)->robotsDirective(request()); @endphp
    @hasSection('meta_robots')
        <meta name="robots" content="@yield('meta_robots')">
    @elseif($seoRobots)
        <meta name="robots" content="{{ $seoRobots }}">
    @else
        <meta name="robots" content="index, follow, max-image-preview:large">
    @endif
    @hasSection('meta_keywords')
        <meta name="keywords" content="@yield('meta_keywords')">
    @else
        <meta name="keywords" content="{{ config('seo.defaults.keywords') }}">
    @endif
    @if($googleVerification = seo_public_token(config('seo.verification.google')))
        <meta name="google-site-verification" content="{{ $googleVerification }}">
    @endif
    @if($bingVerification = seo_public_token(config('seo.verification.bing')))
        <meta name="msvalidate.01" content="{{ $bingVerification }}">
    @endif
    <link rel="canonical" href="{{ seo_canonical_url(trim($__env->yieldContent('canonical')) ?: null) }}">
    <meta property="og:site_name" content="{{ config('app.name') }}">
    <meta property="og:title" content="{!! trim($__env->yieldContent('og_title') ?: $__env->yieldContent('title')) !!}">
    <meta property="og:description" content="{!! trim($__env->yieldContent('og_description') ?: $__env->yieldContent('meta_description')) !!}">
    <meta property="og:url" content="{{ seo_canonical_url(trim($__env->yieldContent('canonical')) ?: null) }}">
    <meta property="og:type" content="@yield('og_type', 'website')">
    <meta property="og:locale" content="{{ config('seo.defaults.locale', 'en_ZA') }}">
    @hasSection('og_image')
        <meta property="og:image" content="@yield('og_image')">
        @hasSection('og_image_alt')
            <meta property="og:image:alt" content="@yield('og_image_alt')">
        @endif
        @hasSection('og_image_width')
            <meta property="og:image:width" content="@yield('og_image_width')">
            <meta property="og:image:height" content="@yield('og_image_height')">
        @endif
    @else
        <meta property="og:image" content="{{ asset('images/logo-stacked.png') }}">
    @endif
    <meta name="twitter:card" content="@yield('twitter_card', 'summary')">
    <meta name="twitter:title" content="{!! trim($__env->yieldContent('og_title') ?: $__env->yieldContent('title')) !!}">
    <meta name="twitter:description" content="{!! trim($__env->yieldContent('og_description') ?: $__env->yieldContent('meta_description')) !!}">
    @hasSection('og_image')
        <meta name="twitter:image" content="@yield('og_image')">
        @hasSection('og_image_alt')
            <meta name="twitter:image:alt" content="@yield('og_image_alt')">
        @endif
    @else
        <meta name="twitter:image" content="{{ asset('images/logo-stacked.png') }}">
    @endif
    <link rel="icon" href="{{ asset('favicon.svg') }}" type="image/svg+xml">
    <link rel="icon" href="{{ asset('favicon.png') }}" type="image/png" sizes="32x32">
    <link rel="apple-touch-icon" href="{{ asset('images/favicon.png') }}">
    <meta name="theme-color" content="#0a1628">
    <link rel="preload" href="{{ public_asset_url('fonts/inter-latin.woff2') }}" as="font" type="font/woff2" crossorigin>
    <link rel="preload" href="{{ public_asset_url('css/bootstrap.min.css') }}" as="style">
    <link rel="preload" href="{{ public_asset_url('css/app.css') }}" as="style">
    <link rel="preload" href="{{ asset('images/logo.png') }}" as="image">
    <link href="{{ public_asset_url('css/inter.css') }}" rel="stylesheet">
    <link href="{{ public_asset_url('css/bootstrap.min.css') }}" rel="stylesheet">
    <link href="{{ public_asset_url('css/app.css') }}" rel="stylesheet">
    @stack('head')
    @stack('schema')
    <script type="application/ld+json">{!! json_encode(app(\App\Services\SeoService::class)->organizationSchema(), JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE) !!}</script>
</head>
<body class="d-flex flex-column min-vh-100">
    @include('partials.analytics')
    <a href="#main-content" class="visually-hidden-focusable skip-link">Skip to content</a>
    @include('partials.header')

    @if(session('success'))
        <div class="container mt-3"><div class="alert alert-success alert-dismissible fade show mb-0" role="alert">{{ session('success') }}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div></div>
    @endif
    @if(session('error'))
        <div class="container mt-3"><div class="alert alert-danger alert-dismissible fade show mb-0" role="alert">{{ session('error') }}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div></div>
    @endif
    @if(session('warning'))
        <div class="container mt-3"><div class="alert alert-warning alert-dismissible fade show mb-0" role="alert">{{ session('warning') }}<button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button></div></div>
    @endif

    <main id="main-content" class="flex-grow-1">@yield('content')</main>

    @include('partials.footer')
    @if(config('chat.enabled', true))
        @include('partials.chat-widget')
    @endif

    <script src="{{ public_asset_url('js/bootstrap.bundle.min.js') }}" defer></script>
    <script src="{{ asset('js/search.js') }}" defer></script>
    <script src="{{ asset('js/analytics-events.js') }}" defer></script>
    @stack('scripts')
</body>
</html>
