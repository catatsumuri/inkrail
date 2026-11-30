<?php

namespace App\Actions;

use App\Models\Article;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class SaveArticle
{
    /** @param array<string, mixed> $attributes */
    public function create(User $owner, array $attributes): Article
    {
        return DB::transaction(function () use ($owner, $attributes): Article {
            $translations = $attributes['translations'] ?? null;
            unset($attributes['translations']);
            $article = new Article;
            $namespaceId = $attributes['namespace_id'] ?? null;
            unset($attributes['namespace_id']);
            $article->fill($attributes);
            $article->user_id = $owner->id;
            $article->namespace_id = $namespaceId;
            $article->saveOrFail();
            if ($translations !== null) {
                $article->replaceTranslations($translations);
            }

            return $article->refresh();
        });
    }

    /** @param array<string, mixed> $attributes */
    public function update(Article $article, array $attributes): Article
    {
        return DB::transaction(function () use ($article, $attributes): Article {
            $translations = $attributes['translations'] ?? null;
            unset($attributes['translations']);
            $article->fill($attributes)->saveOrFail();
            if ($article->wasChanged(['slug', 'is_published', 'published_at', 'zenn_frontmatter'])) {
                $article->increment('edit_version');
            }
            if ($translations !== null) {
                $article->replaceTranslations($translations);
            }

            return $article->refresh();
        });
    }
}
