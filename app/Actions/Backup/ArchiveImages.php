<?php

namespace App\Actions\Backup;

use App\Models\ArticleImage;
use App\Support\JpegSanitizer;
use App\Support\RepositoryImageStore;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use ZipArchive;

/**
 * Verifies and writes the image files of a CreateArticleBackup archive. Shared by
 * the full restore and the single-article package import.
 */
class ArchiveImages
{
    public function __construct(private JpegSanitizer $jpegs) {}

    /**
     * Check every image in the archive before anything is written: the path
     * must be a content-hash name, the file must be present, and its bytes
     * must hash to that name. A damaged archive therefore fails up front
     * instead of half way through the restore.
     *
     * @param  list<array<string, mixed>>  $images
     * @return list<array<string, mixed>>
     */
    public function verified(ZipArchive $zip, array $images): array
    {
        foreach ($images as $image) {
            $imagePath = (string) $image['path'];

            if (preg_match('/\A([0-9a-f]{64})\.(png|jpg|gif|webp)\z/', $imagePath, $matches) !== 1) {
                throw new RuntimeException('The backup archive contains an invalid image path.');
            }

            $stream = $zip->getStream(CreateArticleBackup::FILES_DIRECTORY.$imagePath);

            if (! is_resource($stream)) {
                throw new RuntimeException("The backup archive is missing the image file {$imagePath}.");
            }

            $bytes = stream_get_contents($stream);
            fclose($stream);
            if ($bytes === false) {
                throw new RuntimeException("The image file {$imagePath} could not be read.");
            }
            $this->assertSafe($bytes, $imagePath);

            if (! hash_equals($matches[1], hash('sha256', $bytes))) {
                throw new RuntimeException("The image file {$imagePath} in the backup archive is damaged.");
            }
        }

        return $images;
    }

    /**
     * @param  list<array<string, mixed>>  $images
     * @return list<array<string, mixed>>
     */
    public function verifiedRepository(ZipArchive $zip, array $images): array
    {
        $seen = [];
        foreach ($images as $image) {
            $path = $image['path'] ?? null;
            if (! is_string($path) || ! RepositoryImageStore::isValidPath($path) || isset($seen[$path])
                || ! is_string($image['sha256'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $image['sha256']) !== 1) {
                throw new RuntimeException('The backup archive contains an invalid repository image path or checksum.');
            }
            $seen[$path] = true;
            $stat = $zip->statName(CreateArticleBackup::REPOSITORY_FILES_DIRECTORY.$path);
            if ($stat === false || $stat['size'] > RepositoryImageStore::MAX_BYTES) {
                throw new RuntimeException("The backup archive is missing the repository image file {$path}, or it is too large.");
            }
            $bytes = $zip->getFromName(CreateArticleBackup::REPOSITORY_FILES_DIRECTORY.$path);
            $this->assertSafe((string) $bytes, $path);
            $mime = ['png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp'][pathinfo($path, PATHINFO_EXTENSION)];
            $info = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
            if ($info === false || $info['mime'] !== $mime || ! hash_equals($image['sha256'], hash('sha256', $bytes)) || strlen($bytes) !== ($image['size'] ?? null)) {
                throw new RuntimeException("The repository image file {$path} in the backup archive is damaged.");
            }
        }

        return $images;
    }

    /** @param list<array<string, mixed>> $images */
    public function assertRepositoryDoNotConflict(array $images): void
    {
        $disk = Storage::disk(ArticleImage::disk());
        foreach ($images as $image) {
            $storagePath = RepositoryImageStore::DIRECTORY.'/'.$image['path'];
            if ($disk->exists($storagePath) && ! hash_equals($image['sha256'], hash('sha256', $disk->get($storagePath)))) {
                throw new RuntimeException("Repository image \"{$image['path']}\" already exists with different content; nothing was restored.");
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $images
     * @param  list<string>  $written
     */
    public function restoreRepository(ZipArchive $zip, array $images, array &$written, Closure $check): void
    {
        $disk = Storage::disk(ArticleImage::disk());
        foreach ($images as $image) {
            $check();
            $path = RepositoryImageStore::DIRECTORY.'/'.$image['path'];
            if (! $disk->exists($path)) {
                $bytes = $zip->getFromName(CreateArticleBackup::REPOSITORY_FILES_DIRECTORY.$image['path']);
                if ($bytes === false) {
                    throw new RuntimeException('A repository image file could not be read from the backup.');
                }
                $written[] = $path;
                if (! $disk->put($path, $bytes)) {
                    throw new RuntimeException('A repository image file could not be restored.');
                }
            }
        }
    }

    /**
     * Image files are named after their content, so an existing file is already
     * the right one and is never overwritten. Newly written paths are collected
     * so a failed restore can remove them again.
     *
     * @param  list<array<string, mixed>>  $images
     * @param  callable(?string): int  $resolveUser
     * @param  list<string>  $written
     */
    public function restore(ZipArchive $zip, array $images, callable $resolveUser, array &$written, Closure $check): int
    {
        $disk = Storage::disk(ArticleImage::disk());

        foreach ($images as $image) {
            $check();
            $imagePath = ArticleImage::DIRECTORY.'/'.$image['path'];

            if (! $disk->exists($imagePath)) {
                $written[] = $imagePath;
                if (! $disk->put($imagePath, (string) $zip->getFromName(CreateArticleBackup::FILES_DIRECTORY.$image['path']))) {
                    throw new RuntimeException('An image file could not be restored.');
                }
            }

            DB::table('article_images')->updateOrInsert(['path' => $image['path']], [
                'user_id' => $resolveUser($image['owner']),
                'mime' => $image['mime'],
                'size' => $image['size'],
                'created_at' => $image['created_at'],
                'updated_at' => $image['updated_at'],
            ]);
        }

        return count($images);
    }

    /**
     * @param  list<string>  $paths
     */
    public function discard(array $paths): void
    {
        foreach ($paths as $path) {
            Storage::disk(ArticleImage::disk())->delete($path);
        }
    }

    private function assertSafe(string $bytes, string $path): void
    {
        $info = @getimagesizefromstring($bytes);
        if (($info['mime'] ?? null) !== 'image/jpeg' && ! str_starts_with($bytes, "\xff\xd8")) {
            return;
        }
        try {
            $this->jpegs->assertSafe($bytes);
        } catch (InvalidArgumentException $exception) {
            throw new RuntimeException("JPEG {$path} contains EXIF or cannot be safely verified; nothing was restored.", previous: $exception);
        }
    }
}
