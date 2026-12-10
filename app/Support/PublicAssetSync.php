<?php

namespace App\Support;

class PublicAssetSync
{
    public static function syncIfNeeded(): void
    {
        $publicPath = config('app.public_path');

        if (! $publicPath || ! is_dir($publicPath)) {
            return;
        }

        // Stat-and-copy of public/ into public_html on every request dominates
        // TTFB on shared hosting. Recheck at most once every two minutes.
        $stamp = storage_path('framework/public-asset-sync.stamp');
        if (is_file($stamp) && (time() - (int) filemtime($stamp)) < 120) {
            return;
        }

        try {
            self::syncPublicAssets((string) $publicPath);
        } finally {
            $directory = dirname($stamp);
            if (! is_dir($directory)) {
                @mkdir($directory, 0755, true);
            }
            @touch($stamp);
        }
    }

    public static function syncPublicAssets(string $publicPath): void
    {
        $sourceRoot = base_path('public');

        if (! is_dir($sourceRoot)) {
            return;
        }

        $sourceReal = realpath($sourceRoot);
        $targetReal = realpath($publicPath);

        if ($sourceReal && $targetReal && $sourceReal === $targetReal) {
            return;
        }

        $htaccessSource = $sourceRoot.'/.htaccess';
        $htaccessTarget = $publicPath.'/.htaccess';
        if (is_file($htaccessSource) && (! is_file($htaccessTarget) || (int) filemtime($htaccessSource) > (int) filemtime($htaccessTarget))) {
            self::copyFile($htaccessSource, $htaccessTarget);
        }

        $staleRobots = $publicPath.'/robots.txt';
        if (is_file($staleRobots)) {
            @unlink($staleRobots);
        }

        $canarySource = $sourceRoot.'/css/admin.css';
        $canaryTarget = $publicPath.'/css/admin.css';

        if (! is_file($canarySource)) {
            return;
        }

        if (! is_file($canaryTarget) || filemtime($canarySource) > filemtime($canaryTarget)) {
            self::syncAll($sourceRoot, $publicPath);

            return;
        }

        $imageCanary = '/images/target-range/tr-laptop-14.jpg';
        if (is_file($sourceRoot.$imageCanary) && ! is_file($publicPath.$imageCanary)) {
            self::copyDirectory($sourceRoot.'/images/target-range', $publicPath.'/images/target-range');
        }

        $specialistCanary = '/images/specialist/security-key.jpg';
        $specialistPhotoCanary = '/images/specialist/products/uf-nk-passkey.webp';
        if (
            (is_file($sourceRoot.$specialistCanary) && ! is_file($publicPath.$specialistCanary))
            || (is_file($sourceRoot.$specialistPhotoCanary) && ! is_file($publicPath.$specialistPhotoCanary))
        ) {
            self::copyDirectory($sourceRoot.'/images/specialist', $publicPath.'/images/specialist');
        }

        $blogFeaturedCanary = '/images/blog/featured/macbook-vs-business-laptop.jpg';
        if (
            is_file($sourceRoot.$blogFeaturedCanary)
            && (
                ! is_file($publicPath.$blogFeaturedCanary)
                || filemtime($sourceRoot.$blogFeaturedCanary) > filemtime($publicPath.$blogFeaturedCanary)
            )
        ) {
            self::copyDirectory($sourceRoot.'/images/blog', $publicPath.'/images/blog');
        }

        $jsCanary = '/js/checkout.js';
        if (is_file($sourceRoot.$jsCanary) && (! is_file($publicPath.$jsCanary) || filemtime($sourceRoot.$jsCanary) > filemtime($publicPath.$jsCanary))) {
            self::copyDirectory($sourceRoot.'/js', $publicPath.'/js');
        }

        $chatJs = '/js/chat.js';
        if (is_file($sourceRoot.$chatJs) && (! is_file($publicPath.$chatJs) || filemtime($sourceRoot.$chatJs) > filemtime($publicPath.$chatJs))) {
            self::copyFile($sourceRoot.$chatJs, $publicPath.$chatJs);
        }

        $cssCanary = '/css/app.css';
        if (is_file($sourceRoot.$cssCanary) && (! is_file($publicPath.$cssCanary) || filemtime($sourceRoot.$cssCanary) > filemtime($publicPath.$cssCanary))) {
            self::copyDirectory($sourceRoot.'/css', $publicPath.'/css');
        }

        $fontCanary = '/fonts/inter-latin.woff2';
        if (is_file($sourceRoot.$fontCanary) && (! is_file($publicPath.$fontCanary) || filemtime($sourceRoot.$fontCanary) > filemtime($publicPath.$fontCanary))) {
            self::copyDirectory($sourceRoot.'/fonts', $publicPath.'/fonts');
        }

        $brandCanary = '/images/brands/ubiquiti.svg';
        if (is_file($sourceRoot.$brandCanary) && ! is_file($publicPath.$brandCanary)) {
            self::copyDirectory($sourceRoot.'/images/brands', $publicPath.'/images/brands');
        }
    }

    public static function syncAll(string $sourceRoot, string $publicPath): void
    {
        foreach (['css', 'js', 'fonts', 'images'] as $dir) {
            self::copyDirectory($sourceRoot.'/'.$dir, $publicPath.'/'.$dir);
        }

        foreach (['favicon.svg', 'favicon.png', '.htaccess'] as $file) {
            self::copyFile($sourceRoot.'/'.$file, $publicPath.'/'.$file);
        }

        // Never copy a static robots.txt over the Laravel route. Remove leftovers
        // so Apache does not serve an old WooCommerce file.
        $staleRobots = $publicPath.'/robots.txt';
        if (is_file($staleRobots)) {
            @unlink($staleRobots);
        }
    }

    protected static function copyDirectory(string $sourceDir, string $targetDir): void
    {
        if (! is_dir($sourceDir)) {
            return;
        }

        if (! is_dir($targetDir) && ! mkdir($targetDir, 0755, true)) {
            return;
        }

        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($sourceDir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );

        foreach ($iterator as $item) {
            $relative = substr($item->getPathname(), strlen($sourceDir) + 1);
            $target = $targetDir.'/'.$relative;

            if ($item->isDir()) {
                if (! is_dir($target) && ! mkdir($target, 0755, true)) {
                    continue;
                }

                continue;
            }

            self::copyFile($item->getPathname(), $target);
        }
    }

    public static function ensureFile(string $relativePath): void
    {
        $relativePath = ltrim(str_replace('\\', '/', $relativePath), '/');

        if ($relativePath === '' || str_contains($relativePath, '..')) {
            return;
        }

        $source = base_path('public/'.$relativePath);
        $target = public_path($relativePath);

        if (! is_file($source)) {
            return;
        }

        $sourceRoot = realpath(base_path('public'));
        $targetRoot = realpath(public_path());

        if ($sourceRoot && $targetRoot && $sourceRoot === $targetRoot) {
            return;
        }

        self::copyFile($source, $target);
    }

    protected static function copyFile(string $source, string $target): void
    {
        if (! is_file($source)) {
            return;
        }

        $targetDir = dirname($target);

        if (! is_dir($targetDir)) {
            mkdir($targetDir, 0755, true);
        }

        if (! is_file($target) || filemtime($source) > filemtime($target)) {
            @copy($source, $target);
        }
    }
}
