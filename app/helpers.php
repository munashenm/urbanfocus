<?php

use App\Models\Setting;
use App\Services\SeoIndexPolicy;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

if (! function_exists('public_asset_version')) {
    /** Cache-busting version for a file in Laravel's public directory. */
    function public_asset_version(string $path): ?int
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');

        foreach ([public_path($path), base_path('public/'.$path)] as $file) {
            if (is_file($file)) {
                return filemtime($file) ?: null;
            }
        }

        return null;
    }
}

if (! function_exists('public_asset_url')) {
    /**
     * URL for static public assets (css, js, images).
     * Works on cPanel when files live in Laravel's public/ but the web root is public_html.
     */
    function public_asset_url(string $path): string
    {
        $path = ltrim(str_replace('\\', '/', $path), '/');
        $url = asset($path);
        $version = public_asset_version($path);

        return $version ? $url.'?v='.$version : $url;
    }
}

if (! function_exists('storage_public_url')) {
    /**
     * Public URL for files in storage/app/public.
     * Uses the Laravel storage route so uploads work on cPanel
     * even when public_html/storage symlink is missing.
     */
    function storage_public_url(?string $path): ?string
    {
        if ($path === null || $path === '') {
            return null;
        }

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        return url('/storage/'.ltrim($path, '/'));
    }
}

if (! function_exists('is_catalog_placeholder_path')) {
    /** True when a stored product image path/URL is a placeholder, not a real product photo. */
    function is_catalog_placeholder_path(?string $path): bool
    {
        if ($path === null) {
            return true;
        }

        $value = strtolower(trim(str_replace('\\', '/', $path)));
        if ($value === '') {
            return true;
        }

        foreach ([
            'product-placeholder',
            'image-coming-soon',
            'coming-soon',
            'placeholder.svg',
            'placeholder.jpg',
            'placeholder.png',
            'no-image',
            'noimage',
            'default-product',
            'missing-image',
        ] as $needle) {
            if (str_contains($value, $needle)) {
                return true;
            }
        }

        return false;
    }
}

if (! function_exists('responsive_image_url')) {
    /**
     * Same-origin resized variant of a /storage product image.
     * External URLs and SVGs are returned unchanged.
     */
    function responsive_image_url(?string $url, int $width): string
    {
        $width = in_array($width, [320, 480, 640, 960], true) ? $width : 480;

        if ($url === null || $url === '') {
            return product_image_url();
        }

        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $marker = '/storage/';
        $pos = strpos($path, $marker);
        if ($pos === false) {
            return $url;
        }

        $relative = ltrim(substr($path, $pos + strlen($marker)), '/');
        if ($relative === '' || str_contains($relative, '..') || str_ends_with(strtolower($relative), '.svg')) {
            return $url;
        }

        return url('/img/'.$width.'/'.$relative);
    }
}

if (! function_exists('product_image_url')) {
    /** Display URL for product images — always returns a valid image (placeholder fallback). */
    function product_image_url(?string $storagePath = null): string
    {
        if ($storagePath && ! is_catalog_placeholder_path($storagePath)) {
            return storage_public_url($storagePath) ?? asset('images/product-placeholder.svg');
        }

        return asset('images/product-placeholder.svg');
    }
}

if (! function_exists('seo_meta_description')) {
    /**
     * Build a meta description within SEO length targets (120–160 chars by default).
     *
     * @param  array{type?: string, name?: string, brand?: string|null, category?: string|null}  $context
     */
    function seo_meta_description(string $base, array $context = []): string
    {
        $base = trim(preg_replace('/\s+/u', ' ', strip_tags($base)) ?? '');
        $min = (int) config('seo.defaults.min_description_length', 120);
        $max = (int) config('seo.defaults.max_description_length', 160);

        if ($base !== '' && mb_strlen($base) >= $min) {
            return Str::limit($base, $max, '');
        }

        $name = $context['name'] ?? '';
        $brand = $context['brand'] ?? null;
        $category = $context['category'] ?? null;
        $type = $context['type'] ?? null;

        $suffixes = match ($type) {
            'product' => array_filter([
                $brand ? "Genuine {$brand} product from Urban Focus with VAT invoices, warranty support and nationwide delivery across South Africa." : null,
                'Buy from Urban Focus with VAT invoices, nationwide courier delivery and corporate or bulk procurement support.',
                'Order from Urban Focus — South African IT supplier with professional support and B2B quote options.',
            ]),
            'category' => array_filter([
                $name ? "Shop {$name} at Urban Focus with VAT invoices, nationwide delivery and expert IT support across South Africa." : null,
                'Browse IT products at Urban Focus with secure checkout and nationwide delivery.',
            ]),
            'brand' => array_filter([
                $name ? "Supplier of {$name} products in South Africa. Shop genuine products at Urban Focus with VAT invoices and nationwide delivery." : null,
                'Urban Focus supplies leading IT brands with professional support and delivery across South Africa.',
            ]),
            'article' => [
                'Read IT news and buying guides from Urban Focus — South African supplier of networking, laptops, security and software.',
            ],
            default => [
                'Urban Focus supplies IT hardware and software across South Africa with VAT invoices, secure checkout and nationwide delivery.',
            ],
        };

        $prefix = $base !== '' ? rtrim($base, '.').'. ' : '';

        foreach ($suffixes as $suffix) {
            $combined = $prefix.$suffix;
            if (mb_strlen($combined) >= $min) {
                return Str::limit($combined, $max, '');
            }
        }

        $fallback = $prefix.($suffixes[0] ?? 'Shop IT products online at Urban Focus with nationwide delivery across South Africa.');

        return Str::limit($fallback, $max, '');
    }
}

if (! function_exists('seo_canonical_url')) {
    /**
     * Canonical URL for the current request with tracking parameters removed.
     */
    function seo_canonical_url(?string $url = null): string
    {
        $url = $url ?: url()->current();
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return $url;
        }

        $appUrl = (string) config('app.url', 'https://www.urbanfocus.co.za');
        $appParts = parse_url($appUrl) ?: [];
        $scheme = $appParts['scheme'] ?? ($parts['scheme'] ?? 'https');
        $host = $appParts['host'] ?? ($parts['host'] ?? '');
        if ($host === '') {
            return $url;
        }
        $port = isset($appParts['port']) ? ':'.$appParts['port'] : '';
        $path = $parts['path'] ?? '/';

        parse_str($parts['query'] ?? '', $query);
        $strip = array_fill_keys(array_map('strtolower', array_merge(
            config('seo.tracking_query_params', [
                'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content',
                'gclid', 'fbclid', 'msclkid', 'ttclid', 'mc_cid', 'mc_eid',
            ]),
            class_exists(SeoIndexPolicy::class)
                ? SeoIndexPolicy::JUNK_PARAM_KEYS
                : [],
        )), true);

        $query = array_filter(
            $query,
            function ($key) use ($strip) {
                $key = strtolower((string) $key);
                if (isset($strip[$key])) {
                    return false;
                }
                foreach (['filter_', 'etheme-', 'etheme_'] as $prefix) {
                    if (str_starts_with($key, $prefix)) {
                        return false;
                    }
                }

                return true;
            },
            ARRAY_FILTER_USE_KEY
        );

        $path = $parts['path'] ?? '/';
        if (in_array($path, ['', '/'], true) || $path === '/shop') {
            unset($query['page']);
        }

        $canonical = $scheme.'://'.$host.$port.$path;
        if ($query !== []) {
            $canonical .= '?'.http_build_query($query);
        }

        return $canonical;
    }
}

if (! function_exists('clean_html')) {
    /**
     * Sanitise rich HTML before rendering it unescaped in Blade.
     *
     * Product descriptions and blog content can originate from CSV/feed imports
     * and content sync jobs, so they are treated as untrusted. This strips
     * scripts, iframes, inline event handlers and javascript: URLs while keeping
     * a safe allowlist of formatting tags.
     */
    function clean_html(?string $html): string
    {
        if ($html === null) {
            return '';
        }

        $html = trim($html);

        if ($html === '') {
            return '';
        }

        $allowedTags = [
            'p', 'br', 'b', 'strong', 'i', 'em', 'u', 's', 'ul', 'ol', 'li', 'a',
            'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'span', 'div',
            'table', 'thead', 'tbody', 'tr', 'td', 'th', 'caption', 'img', 'figure',
            'figcaption', 'hr', 'pre', 'code', 'sub', 'sup', 'small',
        ];
        $allowedAttrs = ['href', 'title', 'alt', 'src', 'width', 'height', 'colspan', 'rowspan', 'target', 'rel', 'id', 'class'];

        $previous = libxml_use_internal_errors(true);
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->loadHTML(
            '<?xml encoding="UTF-8"?><div id="uf-clean-root">'.$html.'</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $xpath = new DOMXPath($dom);
        $root = $xpath->query('//*[@id="uf-clean-root"]')->item(0);

        if (! $root instanceof DOMElement) {
            return '';
        }

        foreach (iterator_to_array($xpath->query('//*')) as $node) {
            if (! $node instanceof DOMElement || $node === $root) {
                continue;
            }

            if (! in_array(strtolower($node->nodeName), $allowedTags, true)) {
                $node->parentNode?->removeChild($node);

                continue;
            }

            if (! $node->hasAttributes()) {
                continue;
            }

            foreach (iterator_to_array($node->attributes) as $attr) {
                $name = strtolower($attr->nodeName);

                if (str_starts_with($name, 'on') || ! in_array($name, $allowedAttrs, true)) {
                    $node->removeAttribute($attr->nodeName);

                    continue;
                }

                if (in_array($name, ['href', 'src'], true)) {
                    $value = strtolower(preg_replace('/\s+/', '', (string) $attr->nodeValue) ?? '');

                    $unsafe = str_starts_with($value, 'javascript:')
                        || str_starts_with($value, 'vbscript:')
                        || (str_starts_with($value, 'data:') && ! str_starts_with($value, 'data:image/'));

                    if ($unsafe) {
                        $node->removeAttribute($attr->nodeName);
                    }
                }
            }

            if (strtolower($node->nodeName) === 'a' && strtolower((string) $node->getAttribute('target')) === '_blank') {
                $node->setAttribute('rel', 'noopener noreferrer');
            }
        }

        $out = '';

        foreach (iterator_to_array($root->childNodes) as $child) {
            $out .= $dom->saveHTML($child);
        }

        return $out;
    }
}

if (! function_exists('seo_plain')) {
    /**
     * Decode HTML entities that Blade sections already escaped, repeatedly,
     * so a later {{ }} escapes the text exactly once.
     */
    function seo_plain(?string $value): string
    {
        $value = trim((string) $value);
        $previous = null;
        $guard = 0;

        while ($value !== $previous && $guard < 5) {
            $previous = $value;
            $decoded = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $value) {
                break;
            }
            $value = $decoded;
            $guard++;
        }

        return trim($value);
    }
}

if (! function_exists('seo_public_token')) {
    /**
     * Return a configured analytics/verification token, or null when it is
     * empty or an obvious placeholder (your-code, 123456789, XXXXXXXX, G-XXXX).
     */
    function seo_public_token(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        $lower = strtolower($value);
        $placeholders = [
            'your-code', 'your_code', 'yourcode', 'your-verification-code',
            'your_verification_code', 'your-pixel-id', 'your_pixel_id',
            'changeme', 'change-me', 'change_me', 'placeholder', 'insert-code',
            'insert_code', 'todo', 'test', 'example', 'none', 'null', 'false',
            'n/a', 'na', '123456789', '000000000', 'xxxxxxxx', 'xxxx',
            'google-site-verification', 'msvalidate.01',
        ];
        if (in_array($lower, $placeholders, true)) {
            return null;
        }

        if (preg_match('/^[xX*._\-]+$/', $value)) {
            return null;
        }

        $alnum = preg_replace('/[^a-z0-9]/i', '', $value) ?? '';
        if ($alnum !== '' && preg_match('/^x+$/i', $alnum)) {
            return null;
        }

        if (preg_match('/^(?:g|ua|gtm|aw|gt)-x+(?:-x+)?$/i', $value)) {
            return null;
        }

        return $value;
    }
}

if (! function_exists('seo_is_site_host')) {
    /** True when $host is the configured site or one of its subdomains (www, mail, apex). */
    function seo_is_site_host(string $host): bool
    {
        $host = strtolower(trim($host));
        $appHost = strtolower((string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: ''));

        if ($host === '' || $appHost === '') {
            return false;
        }

        if ($host === $appHost) {
            return true;
        }

        $registrable = preg_replace('/^www\./', '', $appHost) ?? $appHost;
        if ($registrable === '' || $registrable === 'localhost' || filter_var($registrable, FILTER_VALIDATE_IP)) {
            return false;
        }

        return $host === $registrable || str_ends_with($host, '.'.$registrable);
    }
}

if (! function_exists('business_phone_e164')) {
    /**
     * South African national numbers (087…) become E.164 (+2787…).
     * Values that are already E.164 are kept. A leading +0 is treated as national.
     */
    function business_phone_e164(?string $number = null): string
    {
        $raw = trim((string) ($number ?? (config('business.phone_tel') ?: config('business.phone'))));
        if ($raw === '') {
            return '';
        }

        $hasPlus = str_starts_with($raw, '+');
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if ($digits === '') {
            return '';
        }

        if ($hasPlus && str_starts_with($digits, '0')) {
            $hasPlus = false;
        }

        if ($hasPlus) {
            return '+'.$digits;
        }

        if (str_starts_with($digits, '00')) {
            return '+'.substr($digits, 2);
        }

        if (str_starts_with($digits, '27') && strlen($digits) >= 11) {
            return '+'.$digits;
        }

        if (str_starts_with($digits, '0')) {
            return '+27'.substr($digits, 1);
        }

        return '+'.$digits;
    }
}

if (! function_exists('business_configured_value')) {
    /**
     * Admin settings override env/config. A saved empty string stays empty
     * so the storefront does not fall back to a stale env value.
     */
    function business_configured_value(string $settingKey, string $configKey): string
    {
        $fromConfig = trim((string) config($configKey, ''));

        try {
            if (! Schema::hasTable('settings')) {
                return $fromConfig;
            }

            $stored = Setting::get($settingKey, null);
            if ($stored === null) {
                return $fromConfig;
            }

            return trim((string) $stored);
        } catch (Throwable) {
            return $fromConfig;
        }
    }
}

if (! function_exists('business_vat_number')) {
    function business_vat_number(): string
    {
        return business_configured_value('business_vat_number', 'business.vat_number');
    }
}

if (! function_exists('business_company_reg')) {
    function business_company_reg(): string
    {
        return business_configured_value('business_company_reg', 'business.company_reg');
    }
}

if (! function_exists('business_street_address')) {
    /** Street line only. The known "17 Waterloo RD" spelling is normalised to "Rd". */
    function business_street_address(): string
    {
        $line = trim((string) config('business.address.line1'));

        if (preg_match('/^17\s+waterloo\s+rd$/i', $line)) {
            return '17 Waterloo Rd';
        }

        return $line;
    }
}

if (! function_exists('seo_google_review_profile')) {
    /**
     * Homepage Google review badge. Null unless a real rating, count and URL
     * were explicitly enabled. Placeholder defaults are treated as unset.
     *
     * @return array{rating: string, count: string, url: string}|null
     */
    function seo_google_review_profile(): ?array
    {
        $reviews = config('trust.google_reviews', []);
        if (! is_array($reviews) || ! filter_var($reviews['enabled'] ?? false, FILTER_VALIDATE_BOOL)) {
            return null;
        }

        $rating = seo_public_token($reviews['rating'] ?? null);
        $count = seo_public_token($reviews['count'] ?? null);
        $url = seo_public_token($reviews['url'] ?? null);

        if ($rating === null || $count === null || $url === null || filter_var($url, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        if (! is_numeric($rating) || (float) $rating <= 0 || (float) $rating > 5) {
            return null;
        }

        if (! preg_match('/^\d+$/', $count) || (int) $count <= 0) {
            return null;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $path = rtrim((string) parse_url($url, PHP_URL_PATH), '/');
        $normalised = strtolower(rtrim($url, '/'));
        $placeholders = [
            'https://google.com',
            'http://google.com',
            'https://www.google.com',
            'http://www.google.com',
            'https://g.page/r/urbanfocus/review',
            'http://g.page/r/urbanfocus/review',
        ];

        if (in_array($normalised, $placeholders, true)) {
            return null;
        }

        if (in_array($host, ['google.com', 'www.google.com'], true) && ($path === '' || $path === '/')) {
            return null;
        }

        return [
            'rating' => $rating,
            'count' => $count,
            'url' => $url,
        ];
    }
}
