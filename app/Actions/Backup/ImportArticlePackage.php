<?php

namespace App\Actions\Backup;

use App\Models\Article;
use App\Models\ArticleNamespace;
use App\Models\User;
use App\Support\ArticleEyecatch;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use JsonException;
use Throwable;
use ZipArchive;

/**
 * Imports a CreateArticlePackage archive as one new article owned by the
 * importing user. An import never updates anything: if the article's sync ID or
 * slug already exists, the whole import is rejected and nothing is written.
 * Environment links (Zenn, GitHub) are never created, and no namespace is created
 * or assigned except the reserved sandbox one.
 */
class ImportArticlePackage
{
    public const MAX_ENTRIES = 500;

    public const MAX_UNCOMPRESSED_BYTES = 104_857_600;

    public const MAX_MANIFEST_BYTES = 65_536;

    public function __construct(private ArchiveImages $archiveImages, private StoreArticleHistory $storeHistory) {}

    public function __invoke(string $path, User $user): Article
    {
        $zip = new ZipArchive;

        if (! is_file($path) || $zip->open($path) !== true) {
            throw new ArticlePackageRejected(__('The file is not a valid InkRail article package.'));
        }

        $written = [];

        try {
            $this->assertEntriesAreSafe($zip);
            $this->assertManifest($this->readJson($zip, CreateArticleBackup::MANIFEST_FILE));
            $data = $this->readJson($zip, CreateArticleBackup::DATA_FILE);
            $article = $this->validated($data);
            $images = $this->archiveImages->verified($zip, $data['images'] ?? [], strict: true);

            try {
                return DB::transaction(function () use ($zip, $article, $images, $user, &$written): Article {
                    $this->assertNoCollision($article);
                    $id = $this->insert($article, $user);
                    ($this->storeHistory)($id, $article, fn (): ?int => null);
                    $this->archiveImages->restore($zip, $images, fn (?string $username): int => $user->id, $written, fn () => null, preserveExisting: true);

                    return Article::query()->findOrFail($id);
                });
            } catch (UniqueConstraintViolationException $exception) {
                throw new ArticlePackageRejected(__('This article already exists here, or its slug is used by another article. Nothing was imported.'), previous: $exception);
            }
        } catch (Throwable $exception) {
            $this->archiveImages->discard($written);

            throw $exception;
        } finally {
            $zip->close();
        }
    }

    private function assertEntriesAreSafe(ZipArchive $zip): void
    {
        if ($zip->numFiles > self::MAX_ENTRIES) {
            throw new ArticlePackageRejected(__('The article package has too many files.'));
        }

        $total = 0;

        for ($index = 0; $index < $zip->numFiles; $index++) {
            $stat = $zip->statIndex($index);
            $name = $stat['name'] ?? '';

            $allowed = in_array($name, [CreateArticleBackup::MANIFEST_FILE, CreateArticleBackup::DATA_FILE], true)
                || preg_match('/\A'.preg_quote(CreateArticleBackup::FILES_DIRECTORY, '/').'[0-9a-f]{64}\.(png|jpg|gif|webp)\z/', $name) === 1;

            if (! $allowed) {
                throw new ArticlePackageRejected(__('The article package contains an unexpected file.'));
            }

            $size = (int) ($stat['size'] ?? 0);
            $limit = match ($name) {
                CreateArticleBackup::MANIFEST_FILE => self::MAX_MANIFEST_BYTES,
                CreateArticleBackup::DATA_FILE => config()->integer('articles.package_max_data_bytes'),
                default => ArchiveImages::MAX_IMAGE_BYTES,
            };

            if ($size > $limit) {
                throw new ArticlePackageRejected(match ($name) {
                    CreateArticleBackup::MANIFEST_FILE => __('The article package is too large.'),
                    CreateArticleBackup::DATA_FILE => $this->tooLargeMessage('The article text and edit history are :size MiB, over the :limit MiB limit.', $size, $limit),
                    default => $this->tooLargeMessage('An image in the article package is :size MiB, over the :limit MiB limit.', $size, $limit),
                });
            }

            $total += $size;
        }

        if ($total > self::MAX_UNCOMPRESSED_BYTES) {
            throw new ArticlePackageRejected($this->tooLargeMessage('The article package unpacks to :size MiB, over the :limit MiB limit.', $total, self::MAX_UNCOMPRESSED_BYTES));
        }
    }

    /** The size is rounded up so that it never reads as equal to the limit it exceeds. */
    private function tooLargeMessage(string $message, int $size, int $limit): string
    {
        return __($message, [
            'size' => number_format(ceil($size / 1_048_576 * 100) / 100, 2),
            'limit' => round($limit / 1_048_576, 2),
        ]);
    }

    /** @return array<string, mixed> */
    private function readJson(ZipArchive $zip, string $name): array
    {
        $raw = $zip->getFromName($name, $name === CreateArticleBackup::MANIFEST_FILE ? self::MAX_MANIFEST_BYTES : config()->integer('articles.package_max_data_bytes'));

        try {
            $decoded = $raw === false ? null : json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $decoded = null;
        }

        if (! is_array($decoded)) {
            throw new ArticlePackageRejected(__('The file is not a valid InkRail article package.'));
        }

        return $decoded;
    }

    /** @param array<string, mixed> $manifest */
    private function assertManifest(array $manifest): void
    {
        if (($manifest['format'] ?? null) !== CreateArticleBackup::FORMAT || ($manifest['scope'] ?? null) !== 'article'
            || ! is_string($manifest['source_id'] ?? null) || preg_match('/\A[0-9a-f]{64}\z/', $manifest['source_id']) !== 1) {
            throw new ArticlePackageRejected(__('The file is not a valid InkRail article package.'));
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function validated(array $data): array
    {
        $locales = config('articles.locales');
        $date = ['date'];

        $validator = Validator::make($data, [
            'articles' => ['required', 'array', 'size:1'],
            'repository_images' => ['present', 'array', 'size:0'],
            'images' => ['present', 'array', 'max:'.self::MAX_ENTRIES],
            'images.*.path' => ['required', 'string', 'regex:/\A[0-9a-f]{64}\.(png|jpg|gif|webp)\z/', 'distinct'],
            'images.*.mime' => ['required', Rule::in(['image/png', 'image/jpeg', 'image/gif', 'image/webp'])],
            'images.*.size' => ['required', 'integer', 'min:0'],
            'images.*.owner' => ['present', 'nullable', 'string'],
            'images.*.created_at' => ['required', ...$date],
            'images.*.updated_at' => ['required', ...$date],
            'articles.0.sync_id' => ['required', 'uuid'],
            'articles.0.slug' => ['required', 'string', 'max:255', 'regex:/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/'],
            'articles.0.is_published' => ['required', 'boolean'],
            'articles.0.published_at' => ['present', 'nullable', ...$date],
            'articles.0.edit_version' => ['required', 'integer', 'min:0'],
            'articles.0.namespace' => ['present', 'nullable', 'string', 'max:255'],
            'articles.0.created_at' => ['required', ...$date],
            'articles.0.updated_at' => ['required', ...$date],
            'articles.0.zenn_frontmatter' => ['present', 'nullable', 'array'],
            'articles.0.zenn_frontmatter.topics' => ['sometimes', 'array', 'list', 'max:5'],
            'articles.0.zenn_frontmatter.topics.*' => ['required', 'string', 'max:255'],
            'articles.0.zenn_frontmatter.eyecatch' => ['sometimes', 'nullable', 'string', 'max:255', 'regex:'.ArticleEyecatch::PATTERN],
            'articles.0.revisions' => ['present', 'array', 'max:2000'],
            'articles.0.revisions.*.id' => ['required', 'integer', 'distinct'],
            'articles.0.revisions.*.locale' => ['required', Rule::in($locales)],
            'articles.0.revisions.*.title' => ['present', 'nullable', 'string', 'max:255'],
            'articles.0.revisions.*.content' => ['present', 'nullable', 'string'],
            'articles.0.revisions.*.is_deleted' => ['required', 'boolean'],
            'articles.0.revisions.*.user' => ['present', 'nullable', 'string'],
            'articles.0.revisions.*.restored_from_id' => ['present', 'nullable', 'integer'],
            'articles.0.revisions.*.created_at' => ['required', ...$date],
            'articles.0.translations' => ['present', 'array', 'max:'.count($locales)],
            'articles.0.translations.*.locale' => ['required', Rule::in($locales), 'distinct'],
            'articles.0.translations.*.title' => ['present', 'nullable', 'string', 'max:255'],
            'articles.0.translations.*.content' => ['present', 'nullable', 'string'],
            'articles.0.translations.*.current_revision_id' => ['present', 'nullable', 'integer'],
            'articles.0.translations.*.created_at' => ['present', 'nullable', ...$date],
            'articles.0.translations.*.updated_at' => ['present', 'nullable', ...$date],
            'articles.0.translations.*.deleted_at' => ['present', 'nullable', ...$date],
            'articles.0.reviews' => ['present', 'array', 'max:2000'],
            'articles.0.reviews.*.en_revision_id' => ['required', 'integer'],
            'articles.0.reviews.*.ja_revision_id' => ['required', 'integer'],
            'articles.0.reviews.*.user' => ['present', 'nullable', 'string'],
            'articles.0.reviews.*.created_at' => ['required', ...$date],
        ]);

        if ($validator->fails()) {
            throw new ArticlePackageRejected(__('The file is not a valid InkRail article package.'));
        }

        $article = $data['articles'][0];

        if (($article['namespace'] ?? null) === 'sandbox') {
            foreach ([...$article['translations'], ...$article['revisions']] as $entry) {
                if ($entry['locale'] !== 'ja') {
                    throw new ArticlePackageRejected(__('The file is not a valid InkRail article package.'));
                }
            }
        }

        return $article;
    }

    /** @param array<string, mixed> $article */
    private function assertNoCollision(array $article): void
    {
        if (DB::table('articles')->where('sync_id', $article['sync_id'])->exists()) {
            throw new ArticlePackageRejected(__('This article already exists here. Nothing was imported.'));
        }

        if (DB::table('articles')->where('slug', $article['slug'])->exists()) {
            throw new ArticlePackageRejected(__('The slug ":slug" is already used by another article. Nothing was imported.', ['slug' => $article['slug']]));
        }
    }

    /** @param array<string, mixed> $article */
    private function insert(array $article, User $user): int
    {
        $sandbox = ($article['namespace'] ?? null) === 'sandbox';
        $namespaceId = null;

        if ($sandbox) {
            $namespaceId = ArticleNamespace::query()->where('slug', 'sandbox')->value('id')
                ?? throw new ArticlePackageRejected(__('This installation has no Sandbox namespace to import the document into.'));
        }

        $published = ! $sandbox && ! $user->is_sandbox && $article['is_published'];

        return DB::table('articles')->insertGetId([
            'sync_id' => $article['sync_id'],
            'slug' => $article['slug'],
            'user_id' => $user->id,
            'namespace_id' => $namespaceId,
            'is_published' => $published,
            'published_at' => $published ? $article['published_at'] : null,
            'edit_version' => $article['edit_version'],
            'zenn_frontmatter' => $article['zenn_frontmatter'] !== null ? json_encode($article['zenn_frontmatter'], JSON_UNESCAPED_UNICODE) : null,
            'created_at' => $article['created_at'],
            'updated_at' => $article['updated_at'],
        ]);
    }
}
