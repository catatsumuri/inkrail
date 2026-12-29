<?php

namespace App\Actions\Backup;

use App\Actions\StoreArticleImage;
use App\Models\ArticleImage;
use App\Models\Book;
use App\Models\BookChapter;
use App\Support\ArticleEyecatch;
use App\Support\RepositoryImageStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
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
     * Refuses, rather than writes, a package that import would reject or that
     * would arrive with images missing.
     *
     * @return array{images: int}
     */
    public function __invoke(Book $book, string $path): array
    {
        $data = DB::transaction(function () use ($book): array {
            $row = DB::table('books')->where('id', $book->id)->first() ?? throw new RuntimeException('Book not found.');

            return ($this->serializeBook)($row, collect());
        });
        $data = [...$data, 'owner' => null, 'github_files' => []];

        if (count($data['chapters']) > BookChapter::MAX_PER_BOOK) {
            throw new BookPackageRejected(__('The book has too many chapters to export.'));
        }

        $this->assertNoRepositoryImages($data);

        $disk = Storage::disk(ArticleImage::disk());
        $referenced = $this->referencedImagePaths($data);
        $rows = ArticleImage::query()->whereIn('path', array_keys($referenced))->get()->keyBy('path')->all();
        $images = [];
        $missing = 0;

        foreach ($referenced as $imagePath => $mime) {
            $storagePath = ArticleImage::DIRECTORY.'/'.$imagePath;

            if (! $disk->exists($storagePath)) {
                $missing++;

                continue;
            }

            $row = $rows[$imagePath] ?? null;
            $images[] = [
                'path' => $imagePath,
                'mime' => $row === null ? $mime : $row->mime,
                'size' => $disk->size($storagePath),
                'owner' => null,
                'created_at' => ($row === null ? now() : $row->created_at)->toIso8601String(),
                'updated_at' => ($row === null ? now() : $row->updated_at)->toIso8601String(),
            ];
        }

        if ($missing > 0) {
            throw new BookPackageRejected(__('The book cannot be exported because :count image file(s) are missing.', ['count' => $missing]));
        }

        $contents = [
            'namespaces' => [],
            'articles' => [],
            'books' => [$data],
            'images' => $images,
            'repository_images' => [],
        ];
        $this->assertValuesImportable($contents);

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
            CreateArticleBackup::DATA_FILE => $this->encode($contents),
        ];

        $sizes = [];
        foreach ($entries as $name => $entry) {
            $sizes[] = [$name, strlen($entry)];
        }
        foreach ($images as $image) {
            $sizes[] = [CreateArticleBackup::FILES_DIRECTORY.$image['path'], $image['size']];
        }
        ImportBookPackage::reader()->assertWithinLimits($sizes);

        $this->write($path, $entries, array_column($images, 'path'));

        return ['images' => count($images)];
    }

    /**
     * Images are copied one at a time to temporary files, which the zip reads
     * when it is closed, so they are never all held in memory.
     *
     * @param  array<string, string>  $entries
     * @param  list<string>  $imagePaths
     */
    private function write(string $path, array $entries, array $imagePaths): void
    {
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException("Failed to create zip: {$path}");
        }

        $temporary = [];

        try {
            foreach ($entries as $name => $contents) {
                if (! $zip->addFromString($name, $contents)) {
                    throw new RuntimeException("Failed to add zip entry: {$name}");
                }
            }

            foreach ($imagePaths as $imagePath) {
                $file = tempnam(sys_get_temp_dir(), 'inkrail-image-') ?: throw new RuntimeException('Could not create a temporary file.');
                $temporary[] = $file;
                $stream = Storage::disk(ArticleImage::disk())->readStream(ArticleImage::DIRECTORY.'/'.$imagePath);

                if ($stream === null || file_put_contents($file, $stream) === false || ! $zip->addFile($file, CreateArticleBackup::FILES_DIRECTORY.$imagePath)) {
                    throw new RuntimeException("Failed to add image: {$imagePath}");
                }

                fclose($stream);
            }

            if (! $zip->close()) {
                throw new RuntimeException("Failed to save zip: {$path}");
            }
        } catch (\Throwable $exception) {
            @$zip->unchangeAll();
            @$zip->close();

            throw $exception;
        } finally {
            array_map(unlink(...), $temporary);
        }
    }

    /** @param array<string, mixed> $contents */
    private function assertValuesImportable(array $contents): void
    {
        try {
            ImportBookPackage::validated($contents);
        } catch (BookPackageRejected $exception) {
            $previous = $exception->getPrevious();
            $error = $previous instanceof ValidationException ? $previous->validator->errors()->first() : __('Enter a title in at least one language.');

            throw new BookPackageRejected(__('The book cannot be exported because some values are invalid: :error', ['error' => $error]), previous: $exception);
        }
    }

    /**
     * Repository images are shared by every book, so a package does not carry
     * them. A reference only counts when the file exists here; an example path
     * in the text does not.
     *
     * @param  array<string, mixed>  $data
     */
    private function assertNoRepositoryImages(array $data): void
    {
        $candidates = array_filter([ArticleEyecatch::filename($data['cover'])]);

        foreach ($data['chapters'] as $chapter) {
            foreach ($chapter['translations'] as $translation) {
                preg_match_all('~(?<![\w./:-])/images/([^\s)"\'<>?#]+\.(?:png|jpe?g|gif|webp))~', (string) $translation['content'], $matches);
                $candidates = [...$candidates, ...$matches[1]];
            }
        }

        $disk = Storage::disk(ArticleImage::disk());
        $used = array_values(array_filter(array_unique($candidates), fn (string $path): bool => RepositoryImageStore::isValidPath($path)
            && ! $disk->exists(ArticleImage::DIRECTORY.'/'.$path)
            && $disk->exists(RepositoryImageStore::DIRECTORY.'/'.$path)));

        if ($used !== []) {
            throw new BookPackageRejected(__('The book cannot be exported because it uses repository images, which packages do not include: :paths', ['paths' => implode(', ', array_slice($used, 0, 3))]));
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
