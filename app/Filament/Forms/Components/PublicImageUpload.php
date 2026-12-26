<?php

namespace App\Filament\Forms\Components;

use Filament\Forms\Components\BaseFileUpload;
use Filament\Forms\Components\FileUpload;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Shared public-disk image upload for Filament.
 *
 * FilePond hangs on "Waiting for size" when it cannot probe remote files
 * (admin subdomain / CORS). We hydrate name/size/mime from the local disk
 * and always return a same-origin preview URL.
 *
 * Important: never return null just because exists() fails — Filament treats
 * null as "remove this file", which looks like upload hits 100% then vanishes.
 */
final class PublicImageUpload
{
    public static function make(string $name): FileUpload
    {
        return FileUpload::make($name)
            ->image()
            ->disk('public')
            ->visibility('public')
            ->fetchFileInformation(false)
            ->imagePreviewHeight('160')
            ->openable()
            ->downloadable()
            ->maxSize(4096)
            ->getUploadedFileUsing(function (BaseFileUpload $component, string $file, string|array|null $storedFileNames): ?array {
                if (blank($file)) {
                    return null;
                }

                $disk = $component->getDiskName() ?: 'public';
                $storage = Storage::disk($disk);
                $normalized = ltrim(str_replace('\\', '/', $file), '/');

                $absolutePath = null;

                try {
                    $absolutePath = $storage->path($normalized);
                } catch (Throwable) {
                    $absolutePath = null;
                }

                $size = (is_string($absolutePath) && is_file($absolutePath))
                    ? (int) filesize($absolutePath)
                    : 0;

                $mime = (is_string($absolutePath) && is_file($absolutePath))
                    ? (mime_content_type($absolutePath) ?: null)
                    : null;

                if ($mime === null) {
                    $mime = match (strtolower(pathinfo($normalized, PATHINFO_EXTENSION))) {
                        'jpg', 'jpeg' => 'image/jpeg',
                        'png' => 'image/png',
                        'gif' => 'image/gif',
                        'webp' => 'image/webp',
                        'svg' => 'image/svg+xml',
                        default => 'image/jpeg',
                    };
                }

                // Relative same-origin URL so admin.* and apex both preview correctly.
                $url = '/storage/'.$normalized;

                try {
                    $diskUrl = $storage->url($normalized);
                    if (is_string($diskUrl) && str_starts_with($diskUrl, '/')) {
                        $url = $diskUrl;
                    } elseif (is_string($diskUrl) && str_starts_with($diskUrl, 'http')) {
                        $path = parse_url($diskUrl, PHP_URL_PATH);
                        if (is_string($path) && $path !== '') {
                            $url = $path;
                        }
                    }
                } catch (Throwable) {
                    // Keep the /storage/... fallback.
                }

                $displayName = is_array($storedFileNames)
                    ? ($storedFileNames[$file] ?? $storedFileNames[$normalized] ?? basename($normalized))
                    : ($storedFileNames ?: basename($normalized));

                return [
                    'name' => $displayName,
                    'size' => $size > 0 ? $size : 1,
                    'type' => $mime,
                    'url' => $url,
                ];
            });
    }
}
