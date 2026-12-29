<?php

namespace App\Models;

use App\Support\ArticleEyecatch;
use Carbon\CarbonImmutable;
use Database\Factories\BookFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $user_id
 * @property string $slug
 * @property string|null $cover
 * @property string|null $cover_url
 * @property list<string> $topics
 * @property int $toc_depth
 * @property int $price
 * @property bool $is_published
 * @property CarbonImmutable|null $published_at
 * @property string $sync_id
 * @property string $title
 * @property string|null $summary
 */
#[Fillable(['title', 'summary', 'slug', 'cover', 'topics', 'toc_depth', 'price', 'is_published', 'published_at'])]
#[Hidden(['sync_id'])]
class Book extends Model
{
    /** @use HasFactory<BookFactory> */
    use HasFactory;

    /** @var array<string, string> */
    private array $pendingTranslation = [];

    /** @var list<string> */
    protected $with = ['translations'];

    protected $attributes = ['topics' => '[]', 'toc_depth' => 2, 'price' => 0];

    /** @return list<int> Zenn's prices: free, or 200 to 5000 in steps of 100. */
    public static function allowedPrices(): array
    {
        return [0, ...range(200, 5000, 100)];
    }

    protected function casts(): array
    {
        return ['topics' => 'array', 'toc_depth' => 'integer', 'price' => 'integer', 'is_published' => 'boolean', 'published_at' => 'immutable_datetime'];
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return HasMany<BookTranslation, $this> */
    public function translations(): HasMany
    {
        return $this->hasMany(BookTranslation::class);
    }

    /** @return HasMany<BookGithubFile, $this> */
    public function githubFiles(): HasMany
    {
        return $this->hasMany(BookGithubFile::class);
    }

    /** @return HasMany<BookChapter, $this> */
    public function chapters(): HasMany
    {
        return $this->hasMany(BookChapter::class)->orderBy('position')->orderBy('id');
    }

    /**
     * The chapters in reading order with only the columns a listing needs.
     * Chapters always load their translations, so this keeps other chapters' bodies out of memory.
     *
     * @return Collection<int, BookChapter>
     */
    public function chapterOutline(): Collection
    {
        return $this->chapters()->without('translations')
            ->with(['translations' => fn ($query) => $query->select(['id', 'book_chapter_id', 'locale', 'title'])])
            ->get();
    }

    /** @param Builder<Book> $query */
    public function scopePubliclyVisible(Builder $query): void
    {
        $query->where('is_published', true)
            ->where(fn (Builder $query) => $query->whereNull('published_at')->orWhere('published_at', '<=', now()))
            ->when(config('app.demo_mode'), fn (Builder $query) => $query->whereRelation('user', 'is_showcase_owner', true));
    }

    /** @return array{resolvedLocale: string|null, availableLocales: list<string>} */
    public function languageMetadata(): array
    {
        return [
            'resolvedLocale' => $this->resolvedTranslation()?->locale,
            'availableLocales' => array_values($this->translations->pluck('locale')->all()),
        ];
    }

    public function resolvedTranslation(): ?BookTranslation
    {
        foreach (array_unique([app()->getLocale(), config('app.fallback_locale'), ...config('articles.locales')]) as $locale) {
            $translation = $this->translations->firstWhere('locale', $locale);
            if ($translation !== null) {
                return $translation;
            }
        }

        return null;
    }

    public function getCoverUrlAttribute(): ?string
    {
        return $this->cover === null ? null : '/images/'.$this->cover;
    }

    /** Stores a bare image filename; anything that is not one clears the cover. */
    public function setCoverAttribute(?string $value): void
    {
        $this->attributes['cover'] = ArticleEyecatch::filename($value);
    }

    public function getTitleAttribute(): string
    {
        return $this->pendingTranslation['title'] ?? $this->resolvedTranslation()->title ?? '';
    }

    public function setTitleAttribute(string $value): void
    {
        $this->pendingTranslation['title'] = $value;
    }

    public function getSummaryAttribute(): ?string
    {
        return $this->pendingTranslation['summary'] ?? $this->resolvedTranslation()->summary ?? null;
    }

    public function setSummaryAttribute(?string $value): void
    {
        $this->pendingTranslation['summary'] = (string) $value;
    }

    protected static function booted(): void
    {
        static::saved(function (Book $book): void {
            if ($book->pendingTranslation === []) {
                return;
            }
            $locale = app()->getLocale();
            $pending = $book->pendingTranslation;
            $book->pendingTranslation = [];
            DB::transaction(function () use ($book, $locale, $pending): void {
                $translation = $book->translations()->firstOrNew(['locale' => $locale]);
                $translation->title = $pending['title'] ?? $translation->title ?? '';
                $summary = array_key_exists('summary', $pending) ? $pending['summary'] : $translation->summary;
                $translation->summary = $summary === '' ? null : $summary;
                $translation->save();
            });
            $book->unsetRelation('translations');
        });
        static::creating(function (Book $book): void {
            if (blank($book->sync_id)) {
                $book->sync_id = (string) Str::uuid();
            }
            if (blank($book->slug)) {
                $book->slug = Str::lower((string) Str::ulid());
            }
        });
    }
}
