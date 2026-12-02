<?php

namespace App\Actions\Backup;

use App\Actions\StoreArticleImage;
use App\Models\Article;
use App\Models\ArticleImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Writes one article, with its translations, revision history and the uploaded
 * images it references, into a zip that ImportArticlePackage can read. Nothing
 * that belongs to one environment is exported: no Zenn or GitHub links, no
 * owner, no page views, no repository images.
 */
class CreateArticlePackage
{
    public function __construct(private SerializeArticle $serializeArticle) {}

    /**
     * @return array{images: int, missing_images: list<string>}
     */
    public function __invoke(Article $article, string $path): array
    {
        $sandbox = $article->isSandbox();

        $data = DB::transaction(function () use ($article): array {
            $row = DB::table('articles')->where('id', $article->id)->first() ?? throw new RuntimeException('Article not found.');

            return ($this->serializeArticle)($row, DB::table('users')->pluck('username', 'id'), DB::table('article_namespaces')->pluck('slug', 'id'));
        });
        $data = [
            ...$data,
            'owner' => null,
            'revisions' => array_map(fn (array $revision): array => [...$revision, 'user' => null], $data['revisions']),
            'reviews' => array_map(fn (array $review): array => [...$review, 'user' => null], $data['reviews']),
            'namespace' => $sandbox ? 'sandbox' : null,
            'github_source' => null,
            'zenn_repository' => null,
            'zenn_branch' => null,
            'zenn_path' => null,
            'zenn_sha' => null,
            'zenn_local_sha' => null,
        ];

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
                    'scope' => 'article',
                    'source_id' => CreateArticleBackup::sourceId(),
                    'description' => null,
                    'created_at' => now()->toIso8601String(),
                    'article_count' => 1,
                    'namespace_count' => 0,
                    'image_count' => count($images),
                ]),
                CreateArticleBackup::DATA_FILE => $this->encode([
                    'namespaces' => [],
                    'articles' => [$data],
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

        return ['images' => count($images), 'missing_images' => $missing];
    }

    /**
     * Hash-named images mentioned by the article's revisions, translations or frontmatter.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string> MIME type keyed by image path
     */
    private function referencedImagePaths(array $data): array
    {
        $texts = [json_encode($data['zenn_frontmatter'] ?? null)];
        foreach ([...$data['revisions'], ...$data['translations']] as $entry) {
            $texts[] = $entry['content'] ?? null;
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
