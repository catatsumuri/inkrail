<?php

namespace App\Actions\Backup;

use App\Actions\StoreArticleImage;
use App\Actions\Zenn\WithZennSyncLock;
use App\Models\ArticleImage;
use App\Support\RepositoryImageStore;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Writes every article, with its translations, revision history and uploaded
 * images and repository images, into one zip archive that RestoreArticleBackup can read back.
 */
class CreateArticleBackup
{
    public const FORMAT = 3;

    public const DATA_FILE = 'data.json';

    public const MANIFEST_FILE = 'manifest.json';

    public const FILES_DIRECTORY = '_files/';

    public const REPOSITORY_FILES_DIRECTORY = '_repository_files/';

    public function __construct(private WithZennSyncLock $withSyncLock, private ZipArchive $zip, private SerializeArticle $serializeArticle, private SerializeBook $serializeBook) {}

    /**
     * Identify the installation without exporting its encryption key. A changed
     * application URL or key makes an archive belong to another environment.
     */
    public static function sourceId(): string
    {
        return hash_hmac('sha256', 'inkrail-backup-source-v2:'.rtrim((string) config('app.url'), '/'), (string) config('app.key'));
    }

    /**
     * @return array{articles: int, books: int, namespaces: int, images: int, missing_images: list<string>}
     */
    public function __invoke(string $path, ?string $description = null): array
    {
        try {
            return ($this->withSyncLock)(fn (Closure $check): array => DB::transaction(function () use ($path, $description, $check): array {
                DB::table('users')->orderBy('id')->lockForUpdate()->get(['id']);
                DB::table('article_github_sources')->orderBy('id')->lockForUpdate()->get(['id']);
                DB::table('articles')->orderBy('id')->lockForUpdate()->get(['id']);
                DB::table('books')->orderBy('id')->lockForUpdate()->get(['id']);
                DB::table('book_github_files')->orderBy('id')->lockForUpdate()->get(['id']);

                return $this->writeArchive($path, $description, $check);
            }));
        } catch (LockTimeoutException $exception) {
            throw new RuntimeException('GitHub synchronization or another backup operation is in progress. Please try again.', previous: $exception);
        }
    }

    /** @return array{articles: int, books: int, namespaces: int, images: int, missing_images: list<string>} */
    private function writeArchive(string $path, ?string $description, Closure $check): array
    {
        File::ensureDirectoryExists(dirname($path));

        $temporary = @tempnam(dirname($path), '.inkrail-backup-');
        if ($temporary === false) {
            throw new RuntimeException("Failed to create temporary zip: {$path}");
        }

        $zip = $this->zip;
        $opened = false;

        try {
            if ($zip->open($temporary, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException("Failed to create zip: {$path}");
            }
            $opened = true;

            $usernames = DB::table('users')->pluck('username', 'id');

            $namespaces = DB::table('article_namespaces')->orderBy('id')->get();
            $namespaceSlugs = $namespaces->pluck('slug', 'id');

            $articles = DB::table('articles')->orderBy('id')->get()
                ->map(fn (\stdClass $article): array => ($this->serializeArticle)($article, $usernames, $namespaceSlugs))
                ->all();

            $books = DB::table('books')->orderBy('id')->get()
                ->map(fn (\stdClass $book): array => ($this->serializeBook)($book, $usernames))
                ->all();

            $images = [];
            $missingImages = [];
            $disk = Storage::disk(ArticleImage::disk());

            foreach (ArticleImage::query()->orderBy('id')->get() as $image) {
                $check();
                if (! $disk->exists($image->storagePath())) {
                    $missingImages[] = $image->path;

                    continue;
                }

                $this->addEntry(self::FILES_DIRECTORY.$image->path, (string) $disk->get($image->storagePath()));
                $images[] = [
                    'path' => $image->path,
                    'mime' => $image->mime,
                    'size' => $image->size,
                    'owner' => $usernames->get($image->user_id),
                    'created_at' => $image->created_at?->toIso8601String(),
                    'updated_at' => $image->updated_at?->toIso8601String(),
                ];
            }

            foreach ($this->untrackedReferencedImages() as $imagePath => $mime) {
                $check();
                if (! $disk->exists(ArticleImage::DIRECTORY.'/'.$imagePath)) {
                    if ($disk->exists(RepositoryImageStore::DIRECTORY.'/'.$imagePath)) {
                        continue;
                    }
                    $missingImages[] = $imagePath;

                    continue;
                }

                $this->addEntry(self::FILES_DIRECTORY.$imagePath, (string) $disk->get(ArticleImage::DIRECTORY.'/'.$imagePath));
                $images[] = [
                    'path' => $imagePath,
                    'mime' => $mime,
                    'size' => $disk->size(ArticleImage::DIRECTORY.'/'.$imagePath),
                    'owner' => null,
                    'created_at' => now()->toIso8601String(),
                    'updated_at' => now()->toIso8601String(),
                ];
            }

            $repositoryImages = [];
            foreach ($disk->allFiles(RepositoryImageStore::DIRECTORY) as $storagePath) {
                $check();
                $imagePath = substr($storagePath, strlen(RepositoryImageStore::DIRECTORY) + 1);
                if (! RepositoryImageStore::isValidPath($imagePath)) {
                    continue;
                }
                $bytes = $disk->get($storagePath);
                $this->addEntry(self::REPOSITORY_FILES_DIRECTORY.$imagePath, $bytes);
                $repositoryImages[] = ['path' => $imagePath, 'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes)];
            }

            $data = [
                'namespaces' => $namespaces->map(fn (object $namespace): array => [
                    'name' => $namespace->name,
                    'slug' => $namespace->slug,
                    'created_at' => $namespace->created_at,
                    'updated_at' => $namespace->updated_at,
                ])->all(),
                'articles' => $articles,
                'books' => $books,
                'images' => $images,
                'repository_images' => $repositoryImages,
            ];

            $this->addEntry(self::MANIFEST_FILE, $this->encode([
                'format' => self::FORMAT,
                'scope' => 'all',
                'source_id' => self::sourceId(),
                'description' => $description !== null && trim($description) !== '' ? trim($description) : null,
                'created_at' => now()->toIso8601String(),
                'article_count' => count($articles),
                'book_count' => count($books),
                'namespace_count' => count($data['namespaces']),
                'image_count' => count($images) + count($repositoryImages),
            ]));
            $this->addEntry(self::DATA_FILE, $this->encode($data));

            $check();

            if (! @$zip->close()) {
                throw new RuntimeException("Failed to save zip: {$path}");
            }
            $opened = false;

            $check();

            if (! @rename($temporary, $path)) {
                throw new RuntimeException("Failed to publish zip: {$path}");
            }

            return [
                'articles' => count($articles),
                'books' => count($books),
                'namespaces' => count($data['namespaces']),
                'images' => count($images) + count($repositoryImages),
                'missing_images' => $missingImages,
            ];
        } finally {
            if ($opened) {
                try {
                    $zip->unchangeAll();
                    @$zip->close();
                } catch (Throwable) {
                    // Preserve the original failure while discarding the unfinished archive.
                }
            }
            @unlink($temporary);
        }
    }

    private function addEntry(string $name, string $contents): void
    {
        if (! @$this->zip->addFromString($name, $contents)) {
            throw new RuntimeException("Failed to add zip entry: {$name}");
        }
    }

    /**
     * Images that articles, revisions or eyecatches point to but that have no
     * article_images row, mapped to their MIME type. Without this they would
     * silently be left out of the archive.
     *
     * @return array<string, string>
     */
    private function untrackedReferencedImages(): array
    {
        $known = array_flip(ArticleImage::query()->pluck('path')->all());
        $pattern = '/(?<![0-9a-f])[0-9a-f]{64}\.(png|jpg|gif|webp)\b/';
        $found = [];

        $scan = function (?string $text) use ($pattern, $known, &$found): void {
            if ($text !== null && preg_match_all($pattern, $text, $matches) > 0) {
                foreach ($matches[0] as $index => $path) {
                    if (! isset($known[$path])) {
                        $found[$path] = array_flip(StoreArticleImage::EXTENSIONS)[$matches[1][$index]];
                    }
                }
            }
        };

        foreach (['article_revisions', 'article_translations', 'book_chapter_translations'] as $table) {
            foreach (DB::table($table)->select('content')->orderBy('id')->cursor() as $row) {
                $scan($row->content);
            }
        }

        foreach (DB::table('books')->whereNotNull('cover')->pluck('cover') as $cover) {
            $scan($cover);
        }

        foreach (DB::table('articles')->whereNotNull('zenn_frontmatter')->pluck('zenn_frontmatter') as $frontmatter) {
            $scan($frontmatter);
        }

        return $found;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function encode(array $payload): string
    {
        return json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
