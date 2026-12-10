@extends('layouts.app')

@section('title', 'Urban Focus — IT Supplier South Africa | Networking, Laptops & Security')
@section('meta_description', 'Buy laptops, networking, CCTV, Nitrokey FIDO2 security keys and specialist IT in South Africa. Urban Focus supplies with nationwide delivery, VAT invoices and Paystack checkout.')
@section('meta_keywords', 'buy laptops South Africa, networking equipment South Africa, Ubiquiti supplier South Africa, Hikvision supplier South Africa, business IT supplier, computer accessories South Africa')
@section('canonical', route('home'))
@section('og_image', asset('images/logo-stacked.png'))
@if(app(\App\Services\SeoIndexPolicy::class)->shouldNoindex(request()))
@section('meta_robots', 'noindex, follow')
@endif

@section('content')
@if(!empty($blackFridayActive))
    <section class="bf-banner" aria-label="Black Friday">
        <div class="container">
            <a href="{{ route('black-friday') }}">Black Friday specials are on. View the sale prices.</a>
        </div>
    </section>
@endif
{{-- Hero carousel --}}
<section class="hero-carousel">
    <div id="heroCarousel" class="carousel slide carousel-fade" data-bs-ride="carousel">
        <div class="carousel-indicators">
            @foreach($heroSlides as $i => $slide)
                <button type="button" data-bs-target="#heroCarousel" data-bs-slide-to="{{ $i }}" @if($i===0) class="active" @endif aria-label="Slide {{ $i+1 }}"></button>
            @endforeach
        </div>
        <div class="carousel-inner">
            @foreach($heroSlides as $i => $slide)
                <div class="carousel-item hero-slide hero-slide--{{ $slide['theme'] ?? 'navy' }} @if($i===0) active @endif">
                    <div class="container">
                        <div class="row align-items-center min-vh-50">
                            <div class="col-lg-7 hero-content py-5">
                                <span class="hero-eyebrow">{{ $slide['eyebrow'] }}</span>
                                @if($i === 0)
                                    <h1 class="hero-title">{{ $slide['title'] }}</h1>
                                @else
                                    <h2 class="hero-title">{{ $slide['title'] }}</h2>
                                @endif
                                <p class="hero-lead">{{ $slide['subtitle'] }}</p>
                                <div class="d-flex flex-wrap gap-2 mb-4">
                                    @php
                                        $primary = $slide['cta_primary'];
                                        $primaryUrl = isset($primary['params'])
                                            ? route($primary['route'], $primary['params'])
                                            : route($primary['route']);
                                    @endphp
                                    <a href="{{ $primaryUrl }}" class="btn btn-primary btn-lg">{{ $primary['label'] }}</a>
                                    @if(!empty($slide['cta_secondary']))
                                        @php $sec = $slide['cta_secondary']; @endphp
                                        <a href="{{ route($sec['route']) }}" class="btn btn-outline-light btn-lg">{{ $sec['label'] }}</a>
                                    @endif
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
        <button class="carousel-control-prev" type="button" data-bs-target="#heroCarousel" data-bs-slide="prev"><span class="carousel-control-prev-icon"></span></button>
        <button class="carousel-control-next" type="button" data-bs-target="#heroCarousel" data-bs-slide="next"><span class="carousel-control-next-icon"></span></button>
    </div>
</section>

@if(($blackFridayProducts ?? collect())->isNotEmpty())
<section class="bf-home-specials py-5" aria-labelledby="bf-home-heading">
    <div class="container">
        <div class="section-header d-flex flex-wrap justify-content-between align-items-end gap-2 mb-4">
            <div>
                <h2 id="bf-home-heading" class="section-title mb-0">Black Friday Specials</h2>
                <p class="section-subtitle text-muted mb-0 mt-1">Deals end 30 November</p>
            </div>
            <a href="{{ route('black-friday') }}" class="btn btn-primary">View all specials</a>
        </div>
        <div class="bf-home-row">
            @foreach($blackFridayProducts as $product)
                <div class="bf-home-item">
                    @include('partials.product-card', ['product' => $product])
                </div>
            @endforeach
        </div>
    </div>
</section>
@endif

@if($banners->count())
<section class="promo-banners py-4">
    <div class="container">
        <div class="row g-3">
            @foreach($banners as $banner)
                <div class="col-md-{{ $banners->count() === 1 ? '12' : ($banners->count() === 2 ? '6' : '3') }}">
                    <a href="{{ $banner->link ?: route('shop.index') }}" class="promo-banner-card d-block h-100">
                        @if($banner->image)
                            <img src="{{ storage_public_url($banner->image) }}" alt="{{ $banner->title }}" class="promo-banner-img" loading="lazy">
                        @endif
                        <div class="promo-banner-body">
                            <strong>{{ $banner->title }}</strong>
                            @if($banner->subtitle)<span class="d-block small opacity-75">{{ $banner->subtitle }}</span>@endif
                            @if($banner->button_text)<span class="promo-card-link">{{ $banner->button_text }} →</span>@endif
                        </div>
                    </a>
                </div>
            @endforeach
        </div>
    </div>
</section>
@endif

<section class="trust-bar py-3">
    <div class="container">
        <div class="row g-0">
            <div class="col-6 col-md-3 trust-item"><strong>Fast Delivery</strong><span class="small text-muted">Nationwide</span></div>
            <div class="col-6 col-md-3 trust-item"><strong>Secure Checkout</strong><span class="small text-muted">Paystack &amp; EFT</span></div>
            <div class="col-6 col-md-3 trust-item"><strong>Genuine Products</strong><span class="small text-muted">VAT-compliant invoicing</span></div>
            <div class="col-6 col-md-3 trust-item"><strong>Warranty Support</strong><span class="small text-muted">After-sales care</span></div>
        </div>
    </div>
</section>

@if($categories->count())
<section id="shop-by-category" class="py-4 bg-light shop-by-category">
    <div class="container">
        @include('partials.section-header', [
            'title' => 'Shop by Category',
            'subtitle' => 'Core IT products for business, installers and resellers.',
            'url' => route('shop.index'),
            'linkLabel' => 'All categories',
        ])
        <div class="row g-3">
            @foreach($categories as $tile)
                @php $category = $tile->category; @endphp
                <div class="col-6 col-md-4 col-lg-2">
                    <a href="{{ $category->url() }}" class="category-card category-card--premium category-card--compact">
                        <span class="category-card-icon">{{ $categoryIcons[$category->slug] ?? '📦' }}</span>
                        <span class="category-card-title">{{ $tile->label }}</span>
                        @if($tile->blurb !== '')
                            <span class="category-card-sub">{{ $tile->blurb }}</span>
                        @endif
                    </a>
                </div>
            @endforeach
        </div>
    </div>
</section>
@endif

@if($brands->count())
<section class="py-4 brand-showcase">
    <div class="container">
        @include('partials.section-header', [
            'title' => 'Popular Brands',
            'subtitle' => 'Shop Ubiquiti, MikroTik, Hikvision, Dell and more — supplier of leading IT brands in South Africa.',
            'url' => route('brands.index'),
            'linkLabel' => 'Shop All Brands',
        ])
        @include('partials.brand-logos', ['brands' => $brands])
    </div>
</section>
@endif

<section class="py-4 b2b-cta">
    <div class="container">
        <div class="row align-items-center g-4">
            <div class="col-lg-8">
                <h2 class="h3 fw-bold text-white mb-2">Corporate, Government &amp; Bulk Orders</h2>
                <p class="text-white-50 mb-0">Dedicated account support, formal quotes, RFQ processing, bulk pricing and procurement assistance.</p>
            </div>
            <div class="col-lg-4 d-flex flex-wrap gap-2 justify-content-lg-end">
                <a href="{{ route('b2b.quote') }}" class="btn btn-light">Request Quote</a>
                <a href="{{ route('b2b.rfq') }}" class="btn btn-outline-light">Upload RFQ</a>
                <a href="{{ route('b2b.procurement') }}" class="btn btn-outline-light">Procurement</a>
            </div>
        </div>
    </div>
</section>

@if($popularProducts->count())
    @include('partials.home-product-section', [
        'title' => 'Top Selling in South Africa',
        'subtitle' => 'Networking, business laptops, CCTV and specialist IT — the categories SA businesses buy most.',
        'url' => route('shop.index'),
        'linkLabel' => 'Shop All Products',
        'products' => $popularProducts,
    ])
@endif

@if(($specialistProducts ?? collect())->count())
    @include('partials.home-product-section', [
        'title' => 'Specialist Technology',
        'subtitle' => 'Nitrokey FIDO2 keys, PiKVM, private cloud and industrial IoT — in stock for South African buyers.',
        'url' => route('shop.index', ['category' => 'specialist-technology']),
        'linkLabel' => 'Shop Specialist Tech',
        'products' => $specialistProducts,
    ])
@endif

@if($topSellers->count())
    @include('partials.home-product-section', [
        'title' => 'Top Sellers',
        'subtitle' => 'Networking, security and IT products from leading brands like Dahua, TP-Link, Ubiquiti, Dell and Hikvision.',
        'url' => route('shop.index', ['category' => 'networking-connectivity', 'sort' => 'popular']),
        'linkLabel' => 'View All',
        'products' => $topSellers,
        'sectionKey' => 'top_sellers',
        'sectionBrands' => $sectionBrands,
        'bgLight' => true,
    ])
@endif

@if($laptopProducts->count())
    @include('partials.home-product-section', [
        'title' => 'Business Laptops',
        'subtitle' => 'Corporate notebooks and mobile workstations from Dell, HP, Lenovo and more.',
        'url' => route('shop.index', ['category' => 'computing-office/laptops']),
        'products' => $laptopProducts,
        'sectionKey' => 'laptops',
        'sectionBrands' => $sectionBrands,
    ])
@endif

@if($networkingProducts->count())
    @include('partials.home-product-section', [
        'title' => 'Networking Solutions',
        'subtitle' => 'Switches, access points, routers and fibre for ISPs and businesses.',
        'url' => route('shop.index', ['category' => 'networking-connectivity']),
        'products' => $networkingProducts,
        'bgLight' => true,
    ])
@endif

@if($securityProducts->count())
    @include('partials.home-product-section', [
        'title' => 'CCTV & Security',
        'subtitle' => 'Cameras, NVRs and access control from Hikvision, Dahua and more.',
        'url' => route('shop.index', ['category' => 'security-surveillance']),
        'products' => $securityProducts,
        'sectionKey' => 'cctv',
        'sectionBrands' => $sectionBrands,
    ])
@endif

@if($featuredProducts->count())
<section class="py-5">
    <div class="container">
        @include('partials.section-header', ['title' => 'Featured Products', 'url' => route('shop.index')])
        <div class="row g-4">
            @foreach($featuredProducts as $product)
                <div class="col-6 col-md-4 col-lg-3">@include('partials.product-card', ['product' => $product])</div>
            @endforeach
        </div>
    </div>
</section>
@endif

@include('partials.testimonials')

@if(($featuredArticle ?? null) || $articles->count())
<section class="py-5">
    <div class="container">
        @include('partials.section-header', [
            'title' => 'Knowledge Centre',
            'subtitle' => 'Buying guides, product news and industry updates.',
            'url' => route('blog.index'),
            'linkLabel' => 'View Knowledge Centre',
        ])
        @if($featuredArticle ?? null)
            <div class="mb-4">
                @include('partials.article-card', ['article' => $featuredArticle, 'featured' => true])
            </div>
        @endif
        @if($articles->count())
            <div class="row g-4">
                @foreach($articles as $article)
                    <div class="col-md-4">
                        @include('partials.article-card', ['article' => $article])
                    </div>
                @endforeach
            </div>
        @endif
        </div>
    </section>
@endif
@endsection

@push('schema')
<script type="application/ld+json">{!! json_encode(app(\App\Services\SeoService::class)->websiteSchema(), JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT) !!}</script>
@php $faqSchema = app(\App\Services\SeoService::class)->faqSchema(); @endphp
@if($faqSchema !== [])
<script type="application/ld+json">{!! json_encode($faqSchema, JSON_UNESCAPED_SLASHES|JSON_PRETTY_PRINT) !!}</script>
@endif
@endpush
