<?php

return [
    'badges' => [
        ['label' => 'Genuine Products', 'icon' => 'shield'],
        ['label' => 'VAT Invoices', 'icon' => 'receipt'],
        ['label' => 'Warranty Support', 'icon' => 'warranty'],
        ['label' => 'Nationwide Delivery', 'icon' => 'truck'],
        ['label' => 'Secure Checkout', 'icon' => 'lock'],
        ['label' => 'B2B Quotes', 'icon' => 'quote'],
    ],

    /*
     * Real customer quotes only. Leave this empty until a quote can be verified.
     * Each item: name, quote, and optional company and rating (1–5).
     */
    'testimonials' => [],

    'why_buy' => [
        'heading' => 'Why buy from Urban Focus',
        'body' => 'Urban Focus supplies genuine enterprise networking equipment with VAT-compliant invoicing, nationwide delivery and procurement support for businesses, ISPs, installers and public-sector organisations.',
    ],

    'google_reviews' => [
        'enabled' => env('GOOGLE_REVIEWS_ENABLED', false),
        'place_id' => env('GOOGLE_PLACE_ID', ''),
        'rating' => env('GOOGLE_RATING', ''),
        'count' => env('GOOGLE_REVIEW_COUNT', ''),
        'url' => env('GOOGLE_REVIEWS_URL', ''),
    ],
];
