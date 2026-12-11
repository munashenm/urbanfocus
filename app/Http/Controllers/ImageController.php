<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Storage;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ImageController extends Controller
{
    /** @var list<int> */
    private const WIDTHS = [320, 480, 640, 960];

    public function show(int $width, string $path): BinaryFileResponse
    {
        if (! in_array($width, self::WIDTHS, true)) {
            abort(404);
        }

        $path = ltrim(str_replace('\\', '/', $path), '/');
        if ($path === '' || str_contains($path, '..')) {
            abort(404);
        }

        $source = $this->resolveSource($path);
        if (! $source) {
            abort(404);
        }

        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        if (in_array($extension, ['svg', 'gif'], true)) {
            return response()->file($source, [
                'Content-Type' => $extension === 'svg' ? 'image/svg+xml' : 'image/gif',
                'Cache-Control' => 'public, max-age=31536000',
            ]);
        }

        $cached = $this->cachedPath($width, $path, $extension);
        if (! is_file($cached) || filemtime($source) > filemtime($cached)) {
            $this->resize($source, $cached, $width, $extension);
        }

        if (! is_file($cached)) {
            return response()->file($source, [
                'Cache-Control' => 'public, max-age=86400',
            ]);
        }

        return response()->file($cached, [
            'Content-Type' => $this->mime($extension),
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }

    protected function resolveSource(string $path): ?string
    {
        if (Storage::disk('public')->exists($path)) {
            return Storage::disk('public')->path($path);
        }

        $publicFile = public_path('storage/'.$path);
        if (is_file($publicFile)) {
            return $publicFile;
        }

        return null;
    }

    protected function cachedPath(int $width, string $path, string $extension): string
    {
        $extension = in_array($extension, ['png', 'webp', 'jpg', 'jpeg'], true) ? $extension : 'jpg';

        return storage_path('app/image-cache/'.$width.'/'.$path.'.'.$extension);
    }

    protected function resize(string $source, string $destination, int $width, string $extension): void
    {
        if (! function_exists('imagecreatetruecolor')) {
            return;
        }

        $directory = dirname($destination);
        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            return;
        }

        try {
            $image = (new ImageManager(new Driver))->read($source);
            $image->scaleDown(width: $width);
            $encoded = match ($extension) {
                'png' => $image->toPng(),
                'webp' => $image->toWebp(82),
                default => $image->toJpeg(82),
            };
            $encoded->save($destination);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    protected function mime(string $extension): string
    {
        return match ($extension) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            default => 'image/jpeg',
        };
    }
}
