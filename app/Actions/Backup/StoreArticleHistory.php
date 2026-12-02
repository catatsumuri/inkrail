<?php

namespace App\Actions\Backup;

use Illuminate\Support\Facades\DB;

class StoreArticleHistory
{
    /**
     * Replaces the article's translations, revisions and reviews. The query
     * builder is used on purpose: model events would record new revisions.
     *
     * @param  array<string, mixed>  $article
     * @param  callable(?string): ?int  $findUser
     */
    public function __invoke(int $articleId, array $article, callable $findUser): void
    {
        DB::table('article_translation_reviews')->where('article_id', $articleId)->delete();
        DB::table('article_translations')->where('article_id', $articleId)->delete();
        DB::table('article_revisions')->where('article_id', $articleId)->delete();

        $revisionIds = [];

        foreach ($article['revisions'] as $revision) {
            $revisionIds[$revision['id']] = DB::table('article_revisions')->insertGetId([
                'article_id' => $articleId,
                'locale' => $revision['locale'],
                'title' => $revision['title'],
                'content' => $revision['content'],
                'is_deleted' => $revision['is_deleted'],
                'user_id' => $findUser($revision['user']),
                'restored_from_id' => $revisionIds[$revision['restored_from_id']] ?? null,
                'created_at' => $revision['created_at'],
            ]);
        }

        foreach ($article['translations'] as $translation) {
            DB::table('article_translations')->insert([
                'article_id' => $articleId,
                'locale' => $translation['locale'],
                'title' => $translation['title'],
                'content' => $translation['content'],
                'current_revision_id' => $revisionIds[$translation['current_revision_id']] ?? null,
                'created_at' => $translation['created_at'],
                'updated_at' => $translation['updated_at'],
                'deleted_at' => $translation['deleted_at'],
            ]);
        }

        foreach ($article['reviews'] as $review) {
            if (! isset($revisionIds[$review['en_revision_id']], $revisionIds[$review['ja_revision_id']])) {
                continue;
            }

            DB::table('article_translation_reviews')->insert([
                'article_id' => $articleId,
                'en_revision_id' => $revisionIds[$review['en_revision_id']],
                'ja_revision_id' => $revisionIds[$review['ja_revision_id']],
                'user_id' => $findUser($review['user']),
                'created_at' => $review['created_at'],
            ]);
        }
    }
}
