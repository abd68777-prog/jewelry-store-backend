<?php

namespace App\Services\Catalog;

use App\Exceptions\ApiException;
use App\Models\Product;
use App\Models\ProductImage;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Converts an uploaded JPG/PNG/WebP to WebP in three sizes with GD (FR-CAT-12..14).
 */
class ProductImageProcessor
{
    /**
     * Longest side in pixels of each generated size. Images are never upscaled.
     */
    public const SIZES = ['thumb' => 400, 'gallery' => 1000, 'zoom' => 2000];

    public const WEBP_QUALITY = 82;

    /**
     * @return array{path_thumb: string, path_gallery: string, path_zoom: string}
     */
    public function store(UploadedFile $file, Product $product): array
    {
        $source = $this->load($file);
        $name = (string) Str::uuid();
        $disk = Storage::disk(ProductImage::DISK);
        $paths = [];

        try {
            foreach (self::SIZES as $size => $maxSide) {
                $resized = $this->fit($source, $maxSide);

                ob_start();
                imagewebp($resized, null, self::WEBP_QUALITY);
                $contents = (string) ob_get_clean();

                if ($resized !== $source) {
                    imagedestroy($resized);
                }

                $path = "products/{$product->id}/{$name}-{$size}.webp";
                $disk->put($path, $contents);
                $paths["path_{$size}"] = $path;
            }
        } finally {
            imagedestroy($source);
        }

        return $paths;
    }

    public function delete(ProductImage $image): void
    {
        Storage::disk(ProductImage::DISK)->delete([$image->path_thumb, $image->path_gallery, $image->path_zoom]);
    }

    private function load(UploadedFile $file): GdImage
    {
        $image = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));

        if (! $image instanceof GdImage) {
            throw new ApiException('invalid_image', __('The image could not be read. Upload a JPG, PNG or WebP file.'), 422);
        }

        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);

        return $this->applyExifOrientation($image, $file);
    }

    /**
     * Phone photos store their rotation in EXIF; bake it into the pixels so the WebP is upright.
     */
    private function applyExifOrientation(GdImage $image, UploadedFile $file): GdImage
    {
        if (! function_exists('exif_read_data') || ! in_array($file->getMimeType(), ['image/jpeg', 'image/jpg'], true)) {
            return $image;
        }

        $orientation = (int) (@exif_read_data($file->getRealPath())['Orientation'] ?? 1);
        $angle = match ($orientation) {
            3 => 180,
            6 => -90,
            8 => 90,
            default => 0,
        };

        if ($angle === 0) {
            return $image;
        }

        $rotated = imagerotate($image, $angle, 0);
        imagedestroy($image);

        return $rotated;
    }

    private function fit(GdImage $source, int $maxSide): GdImage
    {
        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, $maxSide / max($width, $height));

        if ($scale >= 1) {
            return $source;
        }

        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        return $target;
    }
}
