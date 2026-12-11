@php
    $discount = $product->discountPercent();
    $cardImage = $product->display_image_url;
    $eagerImage = !empty($eagerImage);
@endphp
<div class="product-card h-100{{ $product->stockTone() === 'out-stock' ? ' is-unavailable' : '' }}">
    <a href="{{ route('products.show', $product) }}" class="product-card-image d-block">
        <img
            src="{{ responsive_image_url($cardImage, 480) }}"
            srcset="{{ responsive_image_url($cardImage, 320) }} 320w, {{ responsive_image_url($cardImage, 480) }} 480w, {{ responsive_image_url($cardImage, 640) }} 640w"
            sizes="(max-width: 575px) 46vw, (max-width: 991px) 30vw, 240px"
            alt="{{ $product->imageAlt() }}"
            width="300"
            height="300"
            @if($eagerImage) loading="eager" fetchpriority="high" @else loading="lazy" fetchpriority="low" @endif
            decoding="async"
        >
        @if($product->showsPromoBadge())
            <span class="badge-black-friday">{{ $product->promoLabel() }}@if($discount) · {{ $discount }}% off @endif</span>
        @elseif(!empty($product->is_deal))
            <span class="badge-sale">{{ $product->deal_label ?: 'Sale' }}</span>
        @endif
    </a>
    <div class="product-card-body">
        <div class="product-card-meta">
            @if($product->brand)
                <div class="product-brand">{{ $product->brand }}</div>
            @endif
            @if($product->sku)
                <div class="product-sku small text-muted">SKU: {{ $product->sku }}</div>
            @endif
        </div>
        <h3 class="product-title">
            <a href="{{ route('products.show', $product) }}" title="{{ $product->name }}">{{ $product->name }}</a>
        </h3>
        <div class="product-card-footer">
            <div class="product-price">
                @if($product->isOnSale())
                    <span class="price-old">Was R {{ number_format($product->price, 2) }}</span>
                    <span class="price-current">R {{ number_format($product->effective_price, 2) }}</span>
                @else
                    <span class="price-current">R {{ number_format($product->effective_price, 2) }}</span>
                @endif
            </div>
            <div class="product-stock {{ $product->stockTone() }}">
                {{ $product->availabilityLabel() }}
            </div>
            @if($product->isQuoteOnly())
                <div class="product-card-action">
                    <a href="{{ route('b2b.quote', ['product' => $product->id]) }}" class="btn btn-primary w-100 btn-sm">{{ $product->availabilityKey() === 'contact_licensing' ? 'Contact for licensing' : 'Request a Quote' }}</a>
                </div>
            @elseif($product->isAvailable())
                <form action="{{ route('cart.add', $product) }}" method="POST" class="product-card-action">
                    @csrf
                    <button type="submit" class="btn btn-primary w-100 btn-sm">Add to Cart</button>
                </form>
            @else
                <div class="product-card-action">
                    <a href="{{ route('b2b.quote', ['product' => $product->id]) }}" class="btn btn-outline-primary w-100 btn-sm" data-analytics-event="request_quote_oos">{{ \App\Services\CatalogOosPolicy::ctaLabel() }}</a>
                </div>
            @endif
        </div>
    </div>
</div>
