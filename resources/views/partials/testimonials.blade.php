@php
    $testimonials = array_values(array_filter(config('trust.testimonials', []), function ($item) {
        return is_array($item)
            && trim((string) ($item['name'] ?? '')) !== ''
            && trim((string) ($item['quote'] ?? '')) !== '';
    }));
    $reviews = seo_google_review_profile();
@endphp
@if($testimonials !== [] || $reviews)
<section class="testimonials-section py-5 bg-light">
    <div class="container">
        @include('partials.section-header', [
            'title' => 'Trusted by Businesses Across South Africa',
            'subtitle' => $testimonials !== []
                ? 'What our corporate and SME customers say about Urban Focus.'
                : 'Customer feedback on Google.',
        ])

        @if($testimonials !== [])
        <div class="row g-4">
            @foreach($testimonials as $testimonial)
                <div class="col-md-4">
                    <div class="testimonial-card h-100">
                        <div class="testimonial-stars mb-2" aria-label="{{ (int) ($testimonial['rating'] ?? 5) }} out of 5 stars">
                            @for($i = 0; $i < (int) ($testimonial['rating'] ?? 5); $i++)★@endfor
                        </div>
                        <p class="testimonial-quote">"{{ $testimonial['quote'] }}"</p>
                        <div class="testimonial-author">
                            <strong>{{ $testimonial['name'] }}</strong>
                            @if(!empty($testimonial['company']))
                                <span class="d-block small text-muted">{{ $testimonial['company'] }}</span>
                            @endif
                        </div>
                    </div>
                </div>
            @endforeach
        </div>
        @endif

        @if($reviews)
            <div class="google-reviews-bar mt-4 text-center">
                <div class="d-inline-flex align-items-center gap-3 flex-wrap justify-content-center bg-white border rounded-pill px-4 py-2">
                    <span class="fw-bold">{{ $reviews['rating'] }} ★</span>
                    <span class="text-muted small">Google Reviews · {{ $reviews['count'] }}+ reviews</span>
                    <a href="{{ $reviews['url'] }}" target="_blank" rel="noopener" class="btn btn-sm btn-outline-primary">Leave a Review</a>
                </div>
            </div>
        @endif
    </div>
</section>
@endif
