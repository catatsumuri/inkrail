<?php

namespace App\Actions\Backup;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turns one articles row, with its history, into the array stored in an archive's data.json.
 */
class SerializeArticle
{
    /**
     * @param  Collection<int|string, string|null>  $usernames
     * @param  Collection<int|string, string>  $namespaceSlugs
     * @return array<string, mixed>
     */
    public function __invoke(\stdClass $article, $usernames, $namespaceSlugs): array
    {
        $revisions = DB::table('article_revisions')->where('article_id', $article->id)->orderBy('id')->get();
        $source = DB::table('article_github_sources')->where('article_id', $article->id)->first();
        $sourceData = $source === null ? null : [
            'repository' => $source->repository,
            'branch' => $source->branch,
            'path' => $source->path,
            'remote_sha' => $source->remote_sha,
            'local_fingerprint' => $source->local_fingerprint,
            'frontmatter' => $source->frontmatter === null ? null : json_decode($source->frontmatter, true, flags: JSON_THROW_ON_ERROR),
            'created_at' => $source->created_at,
            'updated_at' => $source->updated_at,
        ];

        return [
            'sync_id' => $article->sync_id,
            'slug' => $article->slug,
            'is_published' => (bool) $article->is_published,
            'published_at' => $article->published_at,
            'edit_version' => $article->edit_version,
            'owner' => $usernames->get($article->user_id),
            'namespace' => $namespaceSlugs->get($article->namespace_id),
            'github_source' => $sourceData,
            'zenn_repository' => $article->zenn_repository,
            'zenn_branch' => $article->zenn_branch,
            'zenn_path' => $article->zenn_path,
            'zenn_sha' => $article->zenn_sha,
            'zenn_local_sha' => $article->zenn_local_sha,
            'zenn_frontmatter' => $article->zenn_frontmatter !== null ? json_decode($article->zenn_frontmatter, true) : null,
            'created_at' => $article->created_at,
            'updated_at' => $article->updated_at,
            'revisions' => $revisions->map(fn (object $revision): array => [
                'id' => $revision->id,
                'locale' => $revision->locale,
                'title' => $revision->title,
                'content' => $revision->content,
                'is_deleted' => (bool) $revision->is_deleted,
                'user' => $usernames->get($revision->user_id),
                'restored_from_id' => $revision->restored_from_id,
                'created_at' => $revision->created_at,
            ])->all(),
            'translations' => DB::table('article_translations')->where('article_id', $article->id)->orderBy('id')->get()
                ->map(fn (object $translation): array => [
                    'locale' => $translation->locale,
                    'title' => $translation->title,
                    'content' => $translation->content,
                    'current_revision_id' => $translation->current_revision_id,
                    'created_at' => $translation->created_at,
                    'updated_at' => $translation->updated_at,
                    'deleted_at' => $translation->deleted_at,
                ])->all(),
            'reviews' => DB::table('article_translation_reviews')->where('article_id', $article->id)->orderBy('id')->get()
                ->map(fn (object $review): array => [
                    'en_revision_id' => $review->en_revision_id,
                    'ja_revision_id' => $review->ja_revision_id,
                    'user' => $usernames->get($review->user_id),
                    'created_at' => $review->created_at,
                ])->all(),
        ];
    }
}
