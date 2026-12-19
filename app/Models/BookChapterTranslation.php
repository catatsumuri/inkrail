<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $book_chapter_id
 * @property string $locale
 * @property string $title
 * @property string $content
 */
#[Fillable(['locale', 'title', 'content'])]
class BookChapterTranslation extends Model
{
    /** @return BelongsTo<BookChapter, $this> */
    public function chapter(): BelongsTo
    {
        return $this->belongsTo(BookChapter::class, 'book_chapter_id');
    }
}
