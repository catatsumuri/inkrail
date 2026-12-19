<?php

namespace App\Models;

use Database\Factories\BookChapterFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int $book_id
 * @property string $slug
 * @property int $position
 * @property bool $free
 * @property string $title
 * @property string $content
 */
#[Fillable(['slug', 'free'])]
class BookChapter extends Model
{
    /** @use HasFactory<BookChapterFactory> */
    use HasFactory;

    public const MAX_PER_BOOK = 100;

    /** @var list<string> */
    protected $with = ['translations'];

    protected function casts(): array
    {
        return ['free' => 'boolean', 'position' => 'integer'];
    }

    /** @return BelongsTo<Book, $this> */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }

    /** @return HasMany<BookChapterTranslation, $this> */
    public function translations(): HasMany
    {
        return $this->hasMany(BookChapterTranslation::class);
    }

    public function resolvedTranslation(): ?BookChapterTranslation
    {
        foreach (array_unique([app()->getLocale(), config('app.fallback_locale'), ...config('articles.locales')]) as $locale) {
            $translation = $this->translations->firstWhere('locale', $locale);
            if ($translation !== null) {
                return $translation;
            }
        }

        return null;
    }

    public function getTitleAttribute(): string
    {
        return $this->resolvedTranslation()->title ?? '';
    }

    public function getContentAttribute(): string
    {
        return $this->resolvedTranslation()->content ?? '';
    }

    /**
     * A locale whose title and content are both blank is not stored; an existing one is kept.
     *
     * @param  array<string, array{title?: ?string, content?: ?string}>  $translations
     */
    public function replaceTranslations(array $translations): void
    {
        DB::transaction(function () use ($translations): void {
            foreach ($translations as $locale => $translation) {
                $title = (string) ($translation['title'] ?? '');
                $content = (string) ($translation['content'] ?? '');
                if ($title === '' && $content === '') {
                    continue;
                }
                $existing = $this->translations()->firstOrNew(['locale' => $locale]);
                $existing->fill(['title' => $title, 'content' => $content])->save();
            }
        });
        $this->unsetRelation('translations');
    }

    protected static function booted(): void
    {
        static::creating(function (BookChapter $chapter): void {
            if (blank($chapter->slug)) {
                $chapter->slug = Str::lower((string) Str::ulid());
            }
            if (blank($chapter->position)) {
                $chapter->position = (int) static::where('book_id', $chapter->book_id)->max('position') + 1;
            }
        });
    }
}
