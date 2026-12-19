<?php

namespace App\Actions\Backup;

use App\Actions\Zenn\WithZennSyncLock;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\DB;
use JsonException;
use RuntimeException;
use ZipArchive;

/**
 * Restores a CreateArticleBackup archive. Articles are matched by sync_id: an
 * existing article is overwritten (translations, revisions and reviews are
 * replaced wholesale), anything else is created. Articles outside the archive
 * are kept. Sandbox source links are restored only in their original environment.
 * The whole restore runs in one transaction.
 */
class RestoreArticleBackup
{
    public function __construct(private WithZennSyncLock $withSyncLock, private ArchiveImages $archiveImages, private StoreArticleHistory $storeHistory, private StoreBook $storeBook) {}

    /**
     * @return array{articles: int, books: int, skipped_book_github_files: int, created: int, updated: int, namespaces: int, images: int, skipped_github_sources: int}
     */
    public function __invoke(string $path, ?User $fallbackUser = null): array
    {
        if (! is_file($path)) {
            throw new RuntimeException("Backup file not found: {$path}");
        }

        $zip = new ZipArchive;

        if ($zip->open($path) !== true) {
            throw new RuntimeException("Failed to open zip: {$path}");
        }

        try {
            $manifest = $this->readManifest($zip);
            $data = $this->readData($zip);
            $restoreSources = hash_equals(CreateArticleBackup::sourceId(), $manifest['source_id']);
            $fallbackUser ??= User::query()->orderBy('id')->first();

            if (! $fallbackUser instanceof User) {
                throw new RuntimeException('Cannot restore articles without an existing user.');
            }

            $users = User::query()->whereNotNull('username')->pluck('id', 'username');
            $resolveUser = fn (?string $username): int => $users->get($username, $fallbackUser->id);

            $images = $this->archiveImages->verified($zip, $data['images'] ?? []);
            $repositoryImages = $this->archiveImages->verifiedRepository($zip, $data['repository_images'] ?? []);
            $writtenImages = [];

            try {
                return ($this->withSyncLock)(function (Closure $check) use ($zip, $data, $users, $resolveUser, $images, $repositoryImages, $restoreSources, &$writtenImages): array {
                    try {
                        return DB::transaction(function () use ($zip, $data, $users, $resolveUser, $images, $repositoryImages, $restoreSources, $check, &$writtenImages): array {
                            DB::table('users')->orderBy('id')->lockForUpdate()->get(['id']);
                            DB::table('article_github_sources')->orderBy('id')->lockForUpdate()->get(['id']);
                            DB::table('articles')->orderBy('id')->lockForUpdate()->get(['id']);
                            DB::table('books')->orderBy('id')->lockForUpdate()->get(['id']);
                            DB::table('book_github_files')->orderBy('id')->lockForUpdate()->get(['id']);
                            foreach ($data['articles'] ?? [] as $article) {
                                $check();
                                $existingId = DB::table('articles')->where('sync_id', $article['sync_id'])->value('id');
                                $this->assertNoConflicts($article, $existingId);
                                $this->assertSourceCanBeRestored($article, $existingId, $restoreSources);
                            }
                            foreach ($data['books'] ?? [] as $book) {
                                $check();
                                $this->storeBook->assertNoConflicts($book, DB::table('books')->where('sync_id', $book['sync_id'])->value('id'), $restoreSources);
                            }
                            $this->archiveImages->assertRepositoryDoNotConflict($repositoryImages);
                            $namespaceIds = $this->restoreNamespaces($data['namespaces'] ?? []);
                            $counts = ['articles' => 0, 'created' => 0, 'updated' => 0, 'skipped_github_sources' => 0];

                            foreach ($data['articles'] ?? [] as $article) {
                                $existingId = DB::table('articles')->where('sync_id', $article['sync_id'])->value('id');

                                $check();
                                $this->assertNoConflicts($article, $existingId);
                                $this->assertSourceCanBeRestored($article, $existingId, $restoreSources);

                                $articleId = $this->storeArticle($article, $existingId, $namespaceIds, $resolveUser, $restoreSources);
                                ($this->storeHistory)($articleId, $article, fn (?string $username): ?int => $users->get($username));

                                $counts['articles']++;
                                $counts[$existingId === null ? 'created' : 'updated']++;
                                if (! $restoreSources && ($article['github_source'] ?? null) !== null) {
                                    $counts['skipped_github_sources']++;
                                }
                            }

                            $bookCount = 0;
                            $skippedBookFiles = 0;
                            foreach ($data['books'] ?? [] as $book) {
                                $check();
                                $stored = ($this->storeBook)($book, DB::table('books')->where('sync_id', $book['sync_id'])->value('id'), $resolveUser, $restoreSources);
                                $bookCount++;
                                $skippedBookFiles += $stored['skipped_files'];
                            }

                            $imageCount = $this->archiveImages->restore($zip, $images, $resolveUser, $writtenImages, $check);
                            $this->archiveImages->restoreRepository($zip, $repositoryImages, $writtenImages, $check);
                            $check();

                            return [
                                ...$counts,
                                'books' => $bookCount,
                                'skipped_book_github_files' => $skippedBookFiles,
                                'namespaces' => count($namespaceIds),
                                'images' => $imageCount + count($repositoryImages),
                            ];
                        });
                    } catch (\Throwable $exception) {
                        $this->archiveImages->discard($writtenImages);

                        throw $exception;
                    }
                });
            } catch (LockTimeoutException $exception) {
                throw new RuntimeException('GitHub synchronization or another backup operation is in progress. Please try again.', previous: $exception);
            }
        } finally {
            $zip->close();
        }
    }

    /**
     * Read and check the manifest of an archive without restoring anything.
     *
     * @return array<string, mixed>
     */
    public function manifest(string $path): array
    {
        $zip = new ZipArchive;

        if (! is_file($path) || $zip->open($path) !== true) {
            throw new RuntimeException('The file is not a valid backup archive.');
        }

        try {
            return $this->readManifest($zip);
        } finally {
            $zip->close();
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(ZipArchive $zip): array
    {
        $manifest = $this->readJson($zip, CreateArticleBackup::MANIFEST_FILE);

        if (($manifest['format'] ?? null) !== CreateArticleBackup::FORMAT) {
            throw new RuntimeException('Unsupported backup format. Create a new backup with the current version of InkRail.');
        }
        if (($manifest['scope'] ?? 'all') !== 'all') {
            throw new RuntimeException('This archive is a single-article package, not a full backup.');
        }
        if (! is_string($manifest['source_id'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $manifest['source_id']) !== 1) {
            throw new RuntimeException('The backup archive is missing its source environment identifier.');
        }

        return $manifest;
    }

    /**
     * @return array<string, mixed>
     */
    private function readData(ZipArchive $zip): array
    {
        $this->readManifest($zip);

        return $this->readJson($zip, CreateArticleBackup::DATA_FILE);
    }

    /**
     * @return array<string, mixed>
     */
    private function readJson(ZipArchive $zip, string $name): array
    {
        $raw = $zip->getFromName($name);

        if ($raw === false) {
            throw new RuntimeException("{$name} is missing from the backup archive.");
        }

        try {
            $decoded = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException("{$name} in the backup archive is malformed.", previous: $exception);
        }

        if (! is_array($decoded)) {
            throw new RuntimeException("{$name} in the backup archive is malformed.");
        }

        return $decoded;
    }

    /**
     * @param  list<array<string, mixed>>  $namespaces
     * @return array<string, int> namespace id keyed by slug
     */
    private function restoreNamespaces(array $namespaces): array
    {
        $ids = [];

        foreach ($namespaces as $namespace) {
            $existingId = DB::table('article_namespaces')->where('slug', $namespace['slug'])->value('id');
            $values = [
                'name' => $namespace['slug'] === 'sandbox' ? 'Sandbox' : $namespace['name'],
                'created_at' => $namespace['created_at'],
                'updated_at' => $namespace['updated_at'],
            ];

            if ($existingId === null) {
                $ids[$namespace['slug']] = DB::table('article_namespaces')->insertGetId(['slug' => $namespace['slug'], ...$values]);
            } else {
                DB::table('article_namespaces')->where('id', $existingId)->update($values);
                $ids[$namespace['slug']] = $existingId;
            }
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $article
     */
    private function assertNoConflicts(array $article, ?int $existingId): void
    {
        $slugTaken = DB::table('articles')->where('slug', $article['slug'])
            ->when($existingId !== null, fn ($query) => $query->where('id', '!=', $existingId))->exists();

        if ($slugTaken) {
            throw new RuntimeException("Slug \"{$article['slug']}\" is already used by a different article; nothing was restored.");
        }

        if ($article['zenn_path'] === null) {
            return;
        }

        $targetTaken = DB::table('articles')
            ->where('zenn_repository', $article['zenn_repository'])
            ->where('zenn_branch', $article['zenn_branch'])
            ->where('zenn_path', $article['zenn_path'])
            ->when($existingId !== null, fn ($query) => $query->where('id', '!=', $existingId))->exists();

        if ($targetTaken) {
            throw new RuntimeException("Zenn path \"{$article['zenn_path']}\" is already linked to a different article; nothing was restored.");
        }
    }

    /** @param array<string, mixed> $article */
    private function assertSourceCanBeRestored(array $article, ?int $existingId, bool $restoreSources): void
    {
        if (! $restoreSources && $existingId !== null && DB::table('article_github_sources')->where('article_id', $existingId)->exists()) {
            throw new RuntimeException('A Sandbox document is already linked to GitHub in this environment. A backup from another environment cannot overwrite it; nothing was restored.');
        }
        $source = $article['github_source'] ?? null;
        if ($source === null) {
            return;
        }
        if ($article['namespace'] !== 'sandbox' || ! is_array($source)
            || ! is_string($source['repository'] ?? null) || preg_match('/\A[A-Za-z0-9_.-]+\/[A-Za-z0-9_.-]+\z/', $source['repository']) !== 1
            || ! is_string($source['branch'] ?? null) || $source['branch'] === ''
            || ! is_string($source['path'] ?? null) || ! str_starts_with($source['path'], 'sandbox/') || ! str_ends_with($source['path'], '.md')
            || preg_match('/[\\\\\x00-\x1f\x7f]/', $source['path']) === 1 || array_intersect(explode('/', $source['path']), ['', '.', '..']) !== []
            || ! is_string($source['remote_sha'] ?? null) || preg_match('/\A[0-9a-f]{40}\z/', $source['remote_sha']) !== 1
            || ! is_string($source['local_fingerprint'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $source['local_fingerprint']) !== 1
            || ! array_key_exists('frontmatter', $source) || ($source['frontmatter'] !== null && ! is_array($source['frontmatter']))) {
            throw new RuntimeException('The backup archive contains invalid Sandbox GitHub source metadata.');
        }
        if (! $restoreSources) {
            return;
        }
        $linked = DB::table('article_github_sources')->where('repository', $source['repository'])->where('branch', $source['branch'])->where('path', $source['path'])
            ->when($existingId !== null, fn ($query) => $query->where('article_id', '!=', $existingId))->exists();
        $regular = DB::table('articles')->where('zenn_repository', $source['repository'])->where('zenn_branch', $source['branch'])->where('zenn_path', $source['path'])->exists();
        if ($linked || $regular) {
            throw new RuntimeException("Sandbox GitHub path \"{$source['path']}\" is already linked to a different article. Its sync ID was not changed; nothing was restored.");
        }
    }

    /**
     * @param  array<string, mixed>  $article
     * @param  array<string, int>  $namespaceIds
     * @param  callable(?string): int  $resolveUser
     */
    private function storeArticle(array $article, ?int $existingId, array $namespaceIds, callable $resolveUser, bool $restoreSources): int
    {
        $values = [
            'slug' => $article['slug'],
            'is_published' => $article['namespace'] === 'sandbox' ? false : $article['is_published'],
            'published_at' => $article['namespace'] === 'sandbox' ? null : ($article['published_at'] ?? null),
            'edit_version' => $article['edit_version'],
            'user_id' => $resolveUser($article['owner']),
            'namespace_id' => $article['namespace'] !== null ? ($namespaceIds[$article['namespace']] ?? null) : null,
            'zenn_repository' => $article['zenn_repository'],
            'zenn_branch' => $article['zenn_branch'],
            'zenn_path' => $article['zenn_path'],
            'zenn_sha' => $article['zenn_sha'],
            'zenn_local_sha' => $article['zenn_local_sha'],
            'zenn_frontmatter' => $article['zenn_frontmatter'] !== null ? json_encode($article['zenn_frontmatter'], JSON_UNESCAPED_UNICODE) : null,
            'created_at' => $article['created_at'],
            'updated_at' => $article['updated_at'],
        ];

        if ($existingId === null) {
            $existingId = DB::table('articles')->insertGetId(['sync_id' => $article['sync_id'], ...$values]);
        } else {
            $existingNamespace = DB::table('articles')->where('id', $existingId)->value('namespace_id');
            if (DB::table('article_namespaces')->where('id', $existingNamespace)->value('slug') === 'sandbox' && $article['namespace'] !== 'sandbox') {
                throw new RuntimeException('Sandbox documents cannot leave their reserved namespace.');
            }
            DB::table('articles')->where('id', $existingId)->update($values);
        }
        if ($restoreSources && $article['namespace'] === 'sandbox' && is_array($article['github_source'] ?? null)) {
            $source = array_intersect_key($article['github_source'], array_flip(['repository', 'branch', 'path', 'remote_sha', 'local_fingerprint', 'frontmatter', 'created_at', 'updated_at']));
            $source['frontmatter'] = $source['frontmatter'] === null ? null : json_encode($source['frontmatter'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            DB::table('article_github_sources')->updateOrInsert(['article_id' => $existingId], $source);
        } elseif ($restoreSources && $article['namespace'] === 'sandbox') {
            DB::table('article_github_sources')->where('article_id', $existingId)->delete();
        }

        return $existingId;
    }
}
