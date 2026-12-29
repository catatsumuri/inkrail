<?php

namespace App\Actions\Backup;

use App\Models\Book;
use App\Models\BookChapter;
use App\Models\User;
use App\Support\ArticleEyecatch;
use App\Support\BookRules;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;
use ZipArchive;

/**
 * Imports a CreateBookPackage archive as one new book owned by the importing
 * user. An import never updates anything: if the book's sync ID or slug already
 * exists, the whole import is rejected and nothing is written. GitHub file
 * records are never created.
 */
class ImportBookPackage
{
    public function __construct(private ArchiveImages $archiveImages, private StoreBook $storeBook) {}

    public function __invoke(string $path, User $user): Book
    {
        $zip = new ZipArchive;

        if (! is_file($path) || $zip->open($path) !== true) {
            throw new BookPackageRejected(__('The file is not a valid InkRail book package.'));
        }

        $written = [];

        try {
            $reader = self::reader();
            $reader->assertEntriesAreSafe($zip);
            $reader->assertManifest($reader->readJson($zip, CreateArticleBackup::MANIFEST_FILE));
            $data = $reader->readJson($zip, CreateArticleBackup::DATA_FILE);
            $book = self::validated($data);
            $images = $this->archiveImages->verified($zip, $data['images'] ?? [], strict: true);

            try {
                return DB::transaction(function () use ($zip, $book, $images, $user, &$written): Book {
                    $this->assertNoCollision($book);
                    $book['is_published'] = $book['is_published'] && ! $user->is_sandbox;
                    $book['published_at'] = $book['is_published'] ? $book['published_at'] : null;
                    $result = ($this->storeBook)($book, null, fn (?string $username): int => $user->id, restoreFiles: false);
                    $this->archiveImages->restore($zip, $images, fn (?string $username): int => $user->id, $written, fn () => null, preserveExisting: true);

                    return Book::query()->findOrFail($result['id']);
                });
            } catch (UniqueConstraintViolationException $exception) {
                throw new BookPackageRejected(__('This book already exists here, or its slug is used by another book. Nothing was imported.'), previous: $exception);
            }
        } catch (Throwable $exception) {
            $this->archiveImages->discard($written);

            throw $exception;
        } finally {
            $zip->close();
        }
    }

    /** Also used by CreateBookPackage, so that it never writes a package this refuses. */
    public static function reader(): PackageArchiveReader
    {
        return new PackageArchiveReader('book', fn (string $message): BookPackageRejected => new BookPackageRejected($message), [
            'invalid' => 'The file is not a valid InkRail book package.',
            'tooMany' => 'The book package has too many files.',
            'unexpected' => 'The book package contains an unexpected file.',
            'manifestTooLarge' => 'The book package is too large.',
            'dataTooLarge' => 'The book text is :size MiB, over the :limit MiB limit.',
            'imageTooLarge' => 'An image in the book package is :size MiB, over the :limit MiB limit.',
            'totalTooLarge' => 'The book package unpacks to :size MiB, over the :limit MiB limit.',
        ]);
    }

    /**
     * Also used by CreateBookPackage, so that it never writes values this refuses.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function validated(array $data): array
    {
        $locales = config('articles.locales');
        $date = ['date'];

        $validator = Validator::make($data, [
            'books' => ['required', 'array', 'size:1'],
            'repository_images' => ['present', 'array', 'size:0'],
            'images' => ['present', 'array', 'max:'.PackageArchiveReader::MAX_ENTRIES],
            'images.*.path' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\.(png|jpg|gif|webp)\z/', 'distinct'],
            'images.*.mime' => ['required', Rule::in(['image/png', 'image/jpeg', 'image/gif', 'image/webp'])],
            'images.*.size' => ['required', 'integer', 'min:0'],
            'images.*.owner' => ['present', 'nullable', 'string'],
            'images.*.created_at' => ['required', ...$date],
            'images.*.updated_at' => ['required', ...$date],
            'books.0.sync_id' => ['required', 'uuid'],
            'books.0.slug' => ['required', ...BookRules::slug()],
            'books.0.cover' => ['present', 'nullable', 'string', 'max:255', 'regex:'.ArticleEyecatch::PATTERN],
            'books.0.topics' => ['present', ...BookRules::topics()],
            'books.0.topics.*' => BookRules::topic(),
            'books.0.toc_depth' => ['required', ...BookRules::tocDepth()],
            'books.0.price' => ['required', ...BookRules::price()],
            'books.0.is_published' => ['required', 'boolean'],
            'books.0.published_at' => ['present', 'nullable', ...$date],
            'books.0.created_at' => ['required', ...$date],
            'books.0.updated_at' => ['required', ...$date],
            'books.0.translations' => ['required', 'array', 'max:'.count($locales)],
            'books.0.translations.*.locale' => ['required', Rule::in($locales), 'distinct'],
            'books.0.translations.*.title' => ['required', 'string', 'max:255'],
            'books.0.translations.*.summary' => ['present', ...BookRules::summary()],
            'books.0.translations.*.created_at' => ['present', 'nullable', ...$date],
            'books.0.translations.*.updated_at' => ['present', 'nullable', ...$date],
            'books.0.chapters' => ['present', 'array', 'max:'.BookChapter::MAX_PER_BOOK],
            'books.0.chapters.*.slug' => ['required', ...BookRules::chapterSlug(), 'distinct:strict'],
            'books.0.chapters.*.position' => ['required', 'integer', 'min:0'],
            'books.0.chapters.*.free' => ['required', 'boolean'],
            'books.0.chapters.*.created_at' => ['present', 'nullable', ...$date],
            'books.0.chapters.*.updated_at' => ['present', 'nullable', ...$date],
            'books.0.chapters.*.translations' => ['present', 'array', 'max:'.count($locales)],
            'books.0.chapters.*.translations.*.locale' => ['required', Rule::in($locales)],
            'books.0.chapters.*.translations.*.title' => ['present', 'string', 'max:255'],
            'books.0.chapters.*.translations.*.content' => ['present', 'string'],
            'books.0.chapters.*.translations.*.created_at' => ['present', 'nullable', ...$date],
            'books.0.chapters.*.translations.*.updated_at' => ['present', 'nullable', ...$date],
        ]);

        if ($validator->fails()) {
            throw new BookPackageRejected(__('The file is not a valid InkRail book package.'), previous: new ValidationException($validator));
        }

        $book = $validator->validated()['books'][0];

        foreach ($book['chapters'] as $chapter) {
            $chapterLocales = array_column($chapter['translations'], 'locale');

            $untitled = array_filter(array_column($chapter['translations'], 'title'), filled(...)) === [];

            if ($untitled || count($chapterLocales) !== count(array_unique($chapterLocales))) {
                throw new BookPackageRejected(__('The file is not a valid InkRail book package.'));
            }
        }

        $book['owner'] = null;
        $book['github_files'] = [];

        return $book;
    }

    /** @param array<string, mixed> $book */
    private function assertNoCollision(array $book): void
    {
        if (DB::table('books')->where('sync_id', $book['sync_id'])->exists()) {
            throw new BookPackageRejected(__('This book already exists here. Nothing was imported.'));
        }

        if (DB::table('books')->where('slug', $book['slug'])->exists()) {
            throw new BookPackageRejected(__('The slug ":slug" is already used by another book. Nothing was imported.', ['slug' => $book['slug']]));
        }
    }
}
