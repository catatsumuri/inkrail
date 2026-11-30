<?php

namespace App\Http\Resources;

use App\Models\Article;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Article */
class ArticleResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'slug' => $this->slug,
            'edit_version' => $this->edit_version,
            'is_published' => $this->is_published,
            'published_at' => $this->published_at,
            'topics' => $this->topics,
            'eyecatch' => $this->eyecatch,
            'updated_at' => $this->updated_at,
            'github_linked' => $this->zenn_path !== null,
            'translations' => $this->translations->mapWithKeys(fn ($translation) => [
                $translation->locale => $translation->only($request->routeIs('api.articles.index') ? ['title'] : ['title', 'content']),
            ]),
        ];
    }
}
