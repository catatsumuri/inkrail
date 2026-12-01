<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Database\Factories\ArticleReferrerFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * How many counted views of an article came from one referring host.
 *
 * @property int $id
 * @property int $article_id
 * @property string $host
 * @property int $count
 * @property CarbonImmutable|null $last_seen_at
 */
#[Fillable(['article_id', 'host', 'count', 'last_seen_at'])]
class ArticleReferrer extends Model
{
    /** @use HasFactory<ArticleReferrerFactory> */
    use HasFactory;

    public $timestamps = false;

    /** @return array<string, string> */
    protected function casts(): array
    {
        return ['last_seen_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<Article, $this> */
    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class);
    }
}
