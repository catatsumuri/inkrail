<?php

namespace App\Actions\Backup;

use App\Actions\StoreArticleImage;
use App\Models\ArticleImage;
use App\Models\Book;
use App\Models\BookChapter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Writes one book, with its translations, chapters and the uploaded images it
 * references, into a zip that ImportBookPackage can read. Nothing that belongs
 * to one environment is exported: no owner and no GitHub file records.
 */
class CreateBookPackage
{
    public function __construct(private SerializeBook $serializeBook) {}

    /**
     * @return array{images: int, missing_images: list<string>}
     */
    public function __invoke(Book $book, string $path): array
    {
        $data = DB::transaction(function () use ($book): array {
            $row = DB::table('books')->where('id', $book->id)->first() ?? throw new RuntimeException('Book not found.');

            return ($this->serializeBook)($row, collect());
        });
        $data = [...$data, 'owner' => null, 'github_files' => []];

        $images = [];
        $files = [];
        $missing = [];
        $disk = Storage::disk(ArticleImage::disk());
        $referenced = $this->referencedImagePaths($data);
        $rows = ArticleImage::query()->whereIn('path', array_keys($referenced))->get()->keyBy('path');

        foreach ($referenced as $imagePath => $mime) {
            $storagePath = ArticleImage::DIRECTORY.'/'.$imagePath;

            if (! $disk->exists($storagePath)) {
                $missing[] = $imagePath;

                continue;
            }

            $row = $rows->all()[$imagePath] ?? null;
            $files[CreateArticleBackup::FILES_DIRECTORY.$imagePath] = (string) $disk->get($storagePath);
            $images[] = [
                'path' => $imagePath,
                'mime' => $row === null ? $mime : $row->mime,
                'size' => $disk->size($storagePath),
                'owner' => null,
                'created_at' => ($row === null ? now() : $row->created_at)->toIso8601String(),
                'updated_at' => ($row === null ? now() : $row->updated_at)->toIso8601String(),
            ];
        }

        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Failed to create zip: {$path}");
        }

        try {
            $entries = [
                CreateArticleBackup::MANIFEST_FILE => $this->encode([
                    'format' => CreateArticleBackup::FORMAT,
                    'scope' => 'book',
                    'source_id' => CreateArticleBackup::sourceId(),
                    'description' => null,
                    'created_at' => now()->toIso8601String(),
                    'book_count' => 1,
                    'chapter_count' => count($data['chapters']),
                    'image_count' => count($images),
                ]),
                CreateArticleBackup::DATA_FILE => $this->encode([
                    'namespaces' => [],
                    'articles' => [],
                    'books' => [$data],
                    'images' => $images,
                    'repository_images' => [],
                ]),
                ...$files,
            ];

            foreach ($entries as $name => $contents) {
                if (! $zip->addFromString($name, $contents)) {
                    throw new RuntimeException("Failed to add zip entry: {$name}");
                }
            }
        } catch (\Throwable $exception) {
            $zip->unchangeAll();
            @$zip->close();

            throw $exception;
        }

        if (! $zip->close()) {
            throw new RuntimeException("Failed to save zip: {$path}");
        }

        $this->assertImportable($path, count($data['chapters']));

        return ['images' => count($images), 'missing_images' => $missing];
    }

    private function assertImportable(string $path, int $chapters): void
    {
        if ($chapters > BookChapter::MAX_PER_BOOK) {
            throw new BookPackageRejected(__('The book has too many chapters to export.'));
        }

        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            throw new RuntimeException("Failed to reopen zip: {$path}");
        }

        try {
            ImportBookPackage::reader()->assertEntriesAreSafe($zip);
        } finally {
            $zip->close();
        }
    }

    /**
     * Hash-named images used as the cover or mentioned in a chapter.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string> MIME type keyed by image path
     */
    private function referencedImagePaths(array $data): array
    {
        $texts = [$data['cover'] ?? null];
        foreach ($data['chapters'] as $chapter) {
            foreach ($chapter['translations'] as $translation) {
                $texts[] = $translation['content'] ?? null;
            }
        }

        $mimes = array_flip(StoreArticleImage::EXTENSIONS);
        $found = [];

        foreach ($texts as $text) {
            if (is_string($text) && preg_match_all('/(?<![0-9a-f])[0-9a-f]{64}\.(png|jpg|gif|webp)\b/', $text, $matches) > 0) {
                foreach ($matches[0] as $index => $imagePath) {
                    $found[$imagePath] = $mimes[$matches[1][$index]];
                }
            }
        }

        return $found;
    }

    /** @param array<string, mixed> $payload */
    private function encode(array $payload): string
    {
        return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
