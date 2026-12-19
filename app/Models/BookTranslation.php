<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $book_id
 * @property string $locale
 * @property string $title
 * @property string|null $summary
 */
#[Fillable(['locale', 'title', 'summary'])]
class BookTranslation extends Model
{
    /** @return BelongsTo<Book, $this> */
    public function book(): BelongsTo
    {
        return $this->belongsTo(Book::class);
    }
}
