<?php

namespace App\Actions;

use App\Models\ArticleImage;
use App\Models\User;
use App\Support\JpegSanitizer;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Sanitize uploaded images and store them under their content hash.
 * Animated GIFs are stored as uploaded so they keep moving.
 */
class StoreArticleImage
{
    public function __construct(private JpegSanitizer $jpegs) {}

    /** @var array<string, string> */
    public const EXTENSIONS = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'];

    public function __invoke(User $user, UploadedFile $file): ArticleImage
    {
        [$bytes, $mime] = $this->encode($file);
        $path = hash('sha256', $bytes).'.'.self::EXTENSIONS[$mime];

        $image = ArticleImage::query()->firstOrNew(['path' => $path]);
        $disk = Storage::disk(ArticleImage::disk());

        if (! $image->exists || ! $disk->exists($image->storagePath())) {
            if (! $disk->put($image->storagePath(), $bytes)) {
                throw new RuntimeException('The article image could not be stored.');
            }
        }

        if ($image->exists) {
            if (! $image->touch()) {
                throw new RuntimeException('The article image metadata could not be saved.');
            }

            return $image;
        }

        if (! $image->fill(['user_id' => $user->id, 'mime' => $mime, 'size' => strlen($bytes)])->save()) {
            throw new RuntimeException('The article image metadata could not be saved.');
        }

        return $image;
    }

    /**
     * @return array{0: string, 1: string} The encoded bytes and their MIME type.
     */
    private function encode(UploadedFile $file): array
    {
        $raw = (string) file_get_contents($file->getRealPath());
        $info = @getimagesizefromstring($raw);
        $mime = $info === false ? '' : $info['mime'];

        if (! isset(self::EXTENSIONS[$mime])) {
            throw new RuntimeException("Unsupported image type [{$mime}].");
        }

        if ($mime === 'image/gif') {
            return [$raw, $mime];
        }

        if ($mime === 'image/jpeg') {
            try {
                return [$this->jpegs->sanitize($raw, (int) config('articles.image_max_dimension')), $mime];
            } catch (InvalidArgumentException $exception) {
                throw ValidationException::withMessages(['image' => $exception->getMessage()]);
            }
        }

        $image = imagecreatefromstring($raw);

        if (! $image instanceof GdImage) {
            throw new RuntimeException('The uploaded file is not a decodable image.');
        }

        $image = $this->scaleDown($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);

        ob_start();

        match ($mime) {
            'image/png' => imagepng($image, null, 6),
            'image/webp' => imagewebp($image, null, 85),
        };

        return [(string) ob_get_clean(), $mime];
    }

    private function scaleDown(GdImage $image): GdImage
    {
        $max = (int) config('articles.image_max_dimension');
        $width = imagesx($image);
        $height = imagesy($image);

        if ($width <= $max && $height <= $max) {
            return $image;
        }

        $scaled = $width >= $height
            ? imagescale($image, $max, (int) round($height * $max / $width))
            : imagescale($image, (int) round($width * $max / $height), $max);

        return $scaled ?: $image;
    }
}
