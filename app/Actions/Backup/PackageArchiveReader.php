<?php

namespace App\Actions\Backup;

use Closure;
use JsonException;
use Throwable;
use ZipArchive;

/**
 * The checks every single-item package import runs before it trusts a zip: the
 * entry names and sizes, and the manifest and data JSON. Wording and the
 * exception type belong to the caller, so articles and books each report in
 * their own terms.
 */
class PackageArchiveReader
{
    public const MAX_ENTRIES = 500;

    public const MAX_UNCOMPRESSED_BYTES = 104_857_600;

    public const MAX_MANIFEST_BYTES = 65_536;

    /**
     * @param  string  $scope  The manifest scope this reader accepts.
     * @param  Closure(string): Throwable  $reject  Builds the exception for a user-facing message.
     * @param  array{invalid: string, tooMany: string, unexpected: string, manifestTooLarge: string, dataTooLarge: string, imageTooLarge: string, totalTooLarge: string}  $messages  Translation keys; the size ones take :size and :limit.
     */
    public function __construct(private string $scope, private Closure $reject, private array $messages) {}

    public function assertEntriesAreSafe(ZipArchive $zip): void
    {
        $this->assertCount($zip->numFiles);

        $entries = [];

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            $name = $stat['name'] ?? '';

            $allowed = in_array($name, [CreateArticleBackup::MANIFEST_FILE, CreateArticleBackup::DATA_FILE], true)
                || preg_match('/\A'.preg_quote(CreateArticleBackup::FILES_DIRECTORY, '/').'[0-9a-f]{64}\.(png|jpg|gif|webp)\z/', $name) === 1;

            if (! $allowed) {
                throw ($this->reject)(__($this->messages['unexpected']));
            }

            $entries[] = [$name, (int) ($stat['size'] ?? 0)];
        }

        $this->assertWithinLimits($entries);
    }

    /**
     * The count and size limits alone, so that an export can check them before
     * it reads any file.
     *
     * @param  list<array{string, int}>  $entries  Entry name and unpacked size.
     */
    public function assertWithinLimits(array $entries): void
    {
        $this->assertCount(count($entries));

        $total = 0;
        $dataLimit = config()->integer('articles.package_max_data_bytes');

        foreach ($entries as [$name, $size]) {
            $limit = match ($name) {
                CreateArticleBackup::MANIFEST_FILE => self::MAX_MANIFEST_BYTES,
                CreateArticleBackup::DATA_FILE => $dataLimit,
                default => ArchiveImages::MAX_IMAGE_BYTES,
            };

            if ($size > $limit) {
                throw ($this->reject)(match ($name) {
                    CreateArticleBackup::MANIFEST_FILE => __($this->messages['manifestTooLarge']),
                    CreateArticleBackup::DATA_FILE => $this->tooLarge($this->messages['dataTooLarge'], $size, $limit),
                    default => $this->tooLarge($this->messages['imageTooLarge'], $size, $limit),
                });
            }

            $total += $size;
        }

        if ($total > self::MAX_UNCOMPRESSED_BYTES) {
            throw ($this->reject)($this->tooLarge($this->messages['totalTooLarge'], $total, self::MAX_UNCOMPRESSED_BYTES));
        }
    }

    private function assertCount(int $count): void
    {
        if ($count > self::MAX_ENTRIES) {
            throw ($this->reject)(__($this->messages['tooMany']));
        }
    }

    /** @return array<string, mixed> */
    public function readJson(ZipArchive $zip, string $name): array
    {
        $raw = $zip->getFromName($name, $name === CreateArticleBackup::MANIFEST_FILE ? self::MAX_MANIFEST_BYTES : config()->integer('articles.package_max_data_bytes'));

        try {
            $decoded = $raw === false ? null : json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $decoded = null;
        }

        if (! is_array($decoded)) {
            throw ($this->reject)(__($this->messages['invalid']));
        }

        return $decoded;
    }

    /** @param array<string, mixed> $manifest */
    public function assertManifest(array $manifest): void
    {
        if (($manifest['format'] ?? null) !== CreateArticleBackup::FORMAT || ($manifest['scope'] ?? null) !== $this->scope
            || ! is_string($manifest['source_id'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $manifest['source_id']) !== 1) {
            throw ($this->reject)(__($this->messages['invalid']));
        }
    }

    /** The size is rounded up so that it never reads as equal to the limit it exceeds. */
    private function tooLarge(string $message, int $size, int $limit): string
    {
        return __($message, [
            'size' => number_format(ceil($size / 1_048_576 * 100) / 100, 2),
            'limit' => round($limit / 1_048_576, 2),
        ]);
    }
}
